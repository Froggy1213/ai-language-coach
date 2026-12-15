"""
One voice session, from job metadata to the last turn.

This is the orchestration layer: it decodes the metadata Laravel sends with the
dispatch, connects the worker to the room, builds the pipeline through the
provider modules, attaches the turn metrics tracker, owns the session duration
timer and the greeting, and decides what a failure at each step means for the
backend's record of the call. The pieces themselves live next door; what is here
is only the order they run in and the policy around the failures.
"""

import asyncio
import inspect
import json
import time
from typing import Any, Awaitable, Callable, Dict, List, Optional

if __package__:  # imported as `agent.session`
    from .backend import close_http_session, report_session_complete, report_session_failure
    from .dialogue import create_llm
    from .livekit_compat import (
        Agent,
        AgentSession,
        AutoSubscribe,
        HAS_METRICS,
        JobContext,
        JobProcess,
        USE_AGENT_SESSION,
        VoicePipelineAgent,
        metrics,
        silero,
    )
    from .observability import logger
    from .prompts import (
        build_greeting,
        build_system_prompt,
        contains_assessment_complete,
        strip_assessment_complete,
        strip_markdown_for_tts,
        strip_markdown_stream,
    )
    from .settings import _env_float, _env_int
    from .speech import create_stt, create_tts
    from .turn_handling import build_turn_handling
    from .turn_metrics import extract_user_transcript
    from .turn_tracker import TurnMetricsTracker
else:  # run as a flat script: `python agent.py`, the container layout, the tests
    from backend import close_http_session, report_session_complete, report_session_failure
    from dialogue import create_llm
    from livekit_compat import (
        Agent,
        AgentSession,
        AutoSubscribe,
        HAS_METRICS,
        JobContext,
        JobProcess,
        USE_AGENT_SESSION,
        VoicePipelineAgent,
        metrics,
        silero,
    )
    from observability import logger
    from prompts import (
        build_greeting,
        build_system_prompt,
        contains_assessment_complete,
        strip_assessment_complete,
        strip_markdown_for_tts,
        strip_markdown_stream,
    )
    from settings import _env_float, _env_int
    from speech import create_stt, create_tts
    from turn_handling import build_turn_handling
    from turn_metrics import extract_user_transcript
    from turn_tracker import TurnMetricsTracker


# Maximum voice session duration in seconds (HIGH-04). Defaults to 15 minutes (900 seconds).
VOICE_MAX_SESSION_SECONDS = _env_float("VOICE_MAX_SESSION_SECONDS", 900.0)

# Maximum learner inactivity duration in seconds before ending a silent session (M8).
VOICE_IDLE_TIMEOUT_SECONDS = _env_float("VOICE_IDLE_TIMEOUT_SECONDS", 180.0)

# Sliding chat-history window (non-system messages) passed to the LLM per turn (M8).
VOICE_MAX_HISTORY_MESSAGES = _env_int("VOICE_MAX_HISTORY_MESSAGES", 20)

# Maximum user turns for lesson/scenario sessions before graceful shutdown (M8).
VOICE_MAX_TURNS = _env_int("VOICE_MAX_TURNS", 40)

# Maximum duration for an adaptive 2-minute placement interview (in seconds).
ASSESSMENT_MAX_SESSION_SECONDS = _env_float("ASSESSMENT_MAX_SESSION_SECONDS", 150.0)

# Short grace delay after the closing assistant message is committed so final TTS audio finishes playing.
ASSESSMENT_COMPLETION_GRACE_SECONDS = _env_float("ASSESSMENT_COMPLETION_GRACE_SECONDS", 1.5)

# Grace window before shutting the job down after the last remote participant
# disconnects, so brief mobile network blips can reconnect without losing the call.
PARTICIPANT_DISCONNECT_GRACE_SECONDS = _env_float("PARTICIPANT_DISCONNECT_GRACE_SECONDS", 6.0)

#: Returned by `_initialize` when a component's factory raised. The job has
#: already been reported by then, and the caller must stop without an exception
#: carrying control flow through the session body.
_FAILED = object()


def _load_vad(ctx) -> Any:
    """
    The VAD `prewarm` already loaded, or a fresh one.

    Loading Silero per job would pay for the model on every call even though the
    process was prewarmed exactly so it would not have to; the fallback keeps a
    job that runs without a prewarm (the tests, a direct invocation) working.
    """
    vad = None
    if hasattr(ctx, "proc") and hasattr(ctx.proc, "userdata") and ctx.proc.userdata is not None:
        vad = ctx.proc.userdata.get("vad")
    if vad is None:
        vad = silero.VAD.load()
    return vad


def prewarm(proc: JobProcess):
    proc.userdata["vad"] = silero.VAD.load()


async def _wait_for_learner(ctx) -> None:
    """
    Wait for the first learner before the greeting is spoken.

    StartVoiceSession returns the browser's token as soon as the AGENT
    participant appears in the room, but that is not the same moment the browser
    is ready to listen: the page still has to call getUserMedia, get microphone
    permission and finish ICE. Speaking the greeting on the next line after
    `session.start()` therefore put it into a room that still had only the agent
    in it, and the learner joined in time to hear the silence after it — the
    first thing they heard was nothing at all. Waiting for the first remote
    participant puts the greeting on the far side of that race.

    `JobContext.wait_for_participant` also connects the room if the job has not
    done so already, and returns immediately when a learner is already in it.

    The wait is bounded by `GREETING_WAIT_SECONDS` (default 60 s) because a job
    that waits forever would hold a worker process (and the backend's
    VOICE_MAX_SESSION_SECONDS cap) for a learner who never arrives. On timeout
    the greeting is still spoken, so a slow join degrades to the previous
    behaviour rather than to a silent session.
    """
    timeout = _env_float("GREETING_WAIT_SECONDS", 60.0)
    waiter = ctx.wait_for_participant()

    # This guard exists only for the failure-path tests in test_turn_metrics.py,
    # which drive entrypoint() with a MagicMock context whose call returns a
    # plain mock: awaiting that would raise where the greeting used to be. A real
    # JobContext always returns a coroutine, so the production path never takes
    # this branch.
    if not inspect.isawaitable(waiter):
        return

    try:
        await asyncio.wait_for(waiter, timeout=timeout)
    except asyncio.TimeoutError:
        logger.warning(
            "No learner joined within %.1fs; speaking the greeting anyway "
            "(GREETING_WAIT_SECONDS)",
            timeout,
        )


def _decode_metadata(ctx) -> Dict[str, Any]:
    """
    The session metadata Laravel attached to the dispatch, or an empty mapping.

    A job with unreadable metadata still takes the call: the learner is in the
    room and silence is the one thing that cannot be repaired. Every field is
    read defensively further down, so `{}` degrades to the defaults.
    """
    if not ctx.job.metadata:
        return {}

    try:
        parsed = json.loads(ctx.job.metadata)
    except json.JSONDecodeError as err:
        logger.warning("Failed to decode job metadata JSON: %s", err)
        return {}

    if not isinstance(parsed, dict):
        logger.warning("Decoded job metadata is not a dict: %r", parsed)
        return {}

    logger.info(
        "Received session metadata: session_id=%s room_name=%s kind=%s grammar_point=%s target_language=%s level=%s",
        parsed.get("session_id"),
        parsed.get("room_name"),
        parsed.get("kind"),
        parsed.get("grammar_point"),
        parsed.get("target_language"),
        parsed.get("level"),
    )
    return parsed


def _resolve_max_session_seconds(metadata: Dict[str, Any]) -> float:
    """Resolve the session duration cap, honoring `max_duration_sec` from job metadata."""
    if metadata.get("kind") == "assessment":
        raw_cap = metadata.get("max_duration_sec")
        if raw_cap is not None:
            try:
                parsed = float(raw_cap)
                if parsed > 0:
                    return max(30.0, min(parsed, 300.0))
            except (TypeError, ValueError):
                pass
        return _env_float("ASSESSMENT_MAX_SESSION_SECONDS", ASSESSMENT_MAX_SESSION_SECONDS)

    default_cap = _env_float("VOICE_MAX_SESSION_SECONDS", VOICE_MAX_SESSION_SECONDS)
    raw_cap = metadata.get("max_duration_sec")
    if raw_cap is not None:
        try:
            parsed = float(raw_cap)
            if parsed > 0:
                return max(1.0, min(parsed, default_cap))
        except (TypeError, ValueError):
            pass
    return default_cap


def _assessment_max_turns(metadata: Dict[str, Any], default: int = 5) -> int:
    """Resolve `max_turns` for assessment mode, clamped to 3..8."""
    raw = metadata.get("max_turns")
    if raw is None:
        return default
    try:
        return max(3, min(8, int(raw)))
    except (TypeError, ValueError):
        return default


def _extract_conversation_item(event: Any) -> tuple[Optional[str], Optional[str]]:
    """Return `(role, text)` from a `conversation_item_added` event, or `(None, None)`."""
    item = getattr(event, "item", event)
    role = getattr(item, "role", None)
    if not isinstance(role, str) or role not in {"user", "assistant"}:
        return None, None

    text = getattr(item, "text_content", None)
    if not isinstance(text, str) or not text.strip():
        content = getattr(item, "content", None)
        if isinstance(content, str):
            text = content
        elif isinstance(content, (list, tuple)):
            text = " ".join(str(part) for part in content if isinstance(part, str))
        else:
            text = None

    if not isinstance(text, str) or not text.strip():
        return None, None
    return role, text.strip()


class AssessmentSessionController:
    """Tracks turns, transcript, and completion reporting for `kind == "assessment"`."""

    def __init__(self, session_id: Optional[int], max_turns: int = 5):
        self.session_id = session_id
        self.max_turns = max_turns
        self.started_at = time.monotonic()
        self.transcript: List[Dict[str, str]] = []
        self.user_turns = 0
        self.should_finish = False
        self.completion_reported = False

    def record_turn(self, role: str, raw_text: Optional[str]) -> bool:
        """Record a user/assistant turn. Returns True if this turn triggers interview completion."""
        if role not in {"user", "assistant"} or not raw_text:
            return False

        has_sentinel = role == "assistant" and contains_assessment_complete(raw_text)
        cleaned = strip_assessment_complete(raw_text).strip()
        if cleaned:
            self.transcript.append({"role": role, "text": cleaned})

        if role == "user":
            self.user_turns += 1
            return False

        if has_sentinel or self.user_turns >= self.max_turns:
            self.should_finish = True
            return True
        return False

    def build_payload(self, reason: str = "assessment_completed") -> Dict[str, Any]:
        duration_sec = max(1, int(round(time.monotonic() - self.started_at)))
        return {
            "reason": reason,
            "user_turns": self.user_turns,
            "duration_sec": duration_sec,
            "transcript": list(self.transcript),
        }

    async def report_completion_once(self, reason: str = "assessment_completed") -> bool:
        if self.completion_reported or not self.session_id or self.user_turns == 0:
            return False
        self.completion_reported = True
        return await report_session_complete(self.session_id, self.build_payload(reason=reason))


def _session_id_from(metadata: Dict[str, Any]) -> Optional[int]:
    """The session id as an int, or None when the metadata had no usable one."""
    raw_session_id = metadata.get("session_id")
    if raw_session_id is None:
        return None
    try:
        return int(raw_session_id)
    except (ValueError, TypeError):
        return None


async def _initialize(
    factory: Callable[[], Any],
    reason: str,
    message: str,
    report: Callable[..., Awaitable[None]],
) -> Any:
    """
    Build one pipeline component, reporting a construction failure the job's way.

    Each component names its own failure reason (`stt_failed`, `llm_failed`, …)
    because that value is validated by the backend's failure report and tells an
    operator which provider refused — "agent_error" for all four would turn a
    missing API key into a generic crash.
    """
    try:
        return factory()
    except Exception as exc:
        await report(exc, reason, message, exc)
        return _FAILED


def _invoke_ctx_shutdown(ctx: Any, reason: str) -> Any:
    """Call `ctx.shutdown` (falling back to `ctx.room.disconnect`) and return any awaitable."""
    if hasattr(ctx, "shutdown") and callable(ctx.shutdown):
        try:
            return ctx.shutdown(reason=reason)
        except TypeError:
            return ctx.shutdown()
    if (
        hasattr(ctx, "room")
        and ctx.room
        and hasattr(ctx.room, "disconnect")
        and callable(ctx.room.disconnect)
    ):
        return ctx.room.disconnect()
    return None


def _trigger_shutdown(ctx: Any, reason: str) -> None:
    """Invoke shutdown from a synchronous callback, scheduling `_shutdown_context` when a loop is active."""
    try:
        asyncio.get_running_loop()
        asyncio.create_task(_shutdown_context(ctx, reason=reason))
        return
    except RuntimeError:
        pass

    try:
        res = _invoke_ctx_shutdown(ctx, reason)
        if inspect.isawaitable(res):
            close_fn = getattr(res, "close", None)
            if callable(close_fn):
                close_fn()
    except Exception as shutdown_exc:
        logger.warning("Error during job shutdown (%s): %s", reason, shutdown_exc)


def _classify_session_error(
    ev: Any,
    *,
    stt: Any = None,
    llm: Any = None,
    tts: Any = None,
) -> tuple[bool, str, Any]:
    """Return `(is_recoverable, fail_reason, error)` for a LiveKit `AgentSession` error event."""
    err = getattr(ev, "error", ev)
    recoverable = getattr(ev, "recoverable", None)
    if recoverable is None:
        recoverable = getattr(err, "recoverable", None)
    is_recoverable = recoverable is True

    source = getattr(ev, "source", None)
    if stt is not None and source is stt:
        return is_recoverable, "stt_failed", err
    if tts is not None and source is tts:
        return is_recoverable, "tts_failed", err
    if llm is not None and source is llm:
        return is_recoverable, "llm_failed", err

    hint = " ".join(
        part
        for part in (
            type(source).__name__ if source is not None else "",
            getattr(type(source), "__module__", "") if source is not None else "",
            str(getattr(err, "label", "") or ""),
            str(getattr(ev, "label", "") or ""),
        )
        if part
    ).lower()
    if "stt" in hint:
        return is_recoverable, "stt_failed", err
    if "tts" in hint or "cartesia" in hint:
        return is_recoverable, "tts_failed", err
    if "llm" in hint:
        return is_recoverable, "llm_failed", err
    return is_recoverable, "agent_error", err


async def _shutdown_context(ctx: Any, reason: str) -> None:
    """Terminate the job cleanly (or disconnect from the room if `ctx.shutdown` is absent)."""
    try:
        res = _invoke_ctx_shutdown(ctx, reason)
        if inspect.isawaitable(res):
            await res
    except Exception as shutdown_exc:
        logger.warning("Error during job shutdown (%s): %s", reason, shutdown_exc)


async def _enforce_max_duration(
    ctx,
    max_session_seconds: float,
    session_id: Optional[int],
    room_name: str,
) -> None:
    """
    Close the job when the session reaches its maximum duration (HIGH-04).

    The backend caps a session at VOICE_MAX_SESSION_SECONDS, but the room is only
    finished once both participants leave; without this the worker would hold a
    process for a learner who stopped talking and never hung up.
    """
    try:
        await asyncio.sleep(max_session_seconds)
        logger.warning(
            "Maximum voice session duration reached (%.1fs). Forcing shutdown for session_id=%s, room=%s",
            max_session_seconds,
            session_id,
            room_name,
        )
        await _shutdown_context(ctx, reason="max_session_duration_reached")
    except asyncio.CancelledError:
        pass
    except Exception as dur_exc:
        logger.warning("Error during max session duration shutdown: %s", dur_exc)


def _register_participant_disconnect(
    ctx,
    room_name: str,
    grace_seconds: Optional[float] = None,
) -> Callable[[], None]:
    """
    Shut the job down after a short grace period when the last remote participant
    leaves the room, cancelling the shutdown if the learner reconnects in time.

    livekit-agents' RoomIO closes the AgentSession on a client-initiated
    disconnect (`close_on_disconnect=True`), but that is all it does: the job and
    the agent participant stay in the room, so the room never becomes empty. The
    backend then only learns the session ended from `room_finished`, after
    VOICE_MAX_SESSION_SECONDS (15 minutes) plus the room's empty timeout — a
    quarter of an hour in which the worker holds a process for nobody and the
    learner's session stays open.

    A brief grace period (~6 s by default) lets a mobile learner survive a
    momentary network handoff without killing the call, while still closing the
    room promptly once they have actually left.
    """
    if not hasattr(ctx.room, "on"):
        return lambda: None

    resolved_grace = (
        max(0.0, float(grace_seconds))
        if grace_seconds is not None
        else max(
            0.0,
            _env_float(
                "PARTICIPANT_DISCONNECT_GRACE_SECONDS",
                PARTICIPANT_DISCONNECT_GRACE_SECONDS,
            ),
        )
    )
    grace_task: Optional[asyncio.Task] = None

    def cancel_grace_timer() -> None:
        nonlocal grace_task
        if grace_task and not grace_task.done() and grace_task is not asyncio.current_task():
            grace_task.cancel()
        grace_task = None

    @ctx.room.on("participant_connected")
    def _on_participant_joined(participant):
        if grace_task and not grace_task.done():
            logger.info(
                "Learner %s reconnected to room %s; cancelling pending disconnect shutdown",
                getattr(participant, "identity", "unknown"),
                room_name,
            )
            cancel_grace_timer()

    @ctx.room.on("participant_disconnected")
    def _on_participant_left(participant):
        nonlocal grace_task
        if ctx.room.remote_participants:
            return

        identity = getattr(participant, "identity", "unknown")
        if resolved_grace <= 0:
            logger.info(
                "Learner %s left room %s; shutting the agent job down",
                identity,
                room_name,
            )
            _trigger_shutdown(ctx, "participant_disconnected")
            return

        if grace_task and not grace_task.done():
            return

        logger.info(
            "Learner %s left room %s; waiting %.1fs grace period before shutdown",
            identity,
            room_name,
            resolved_grace,
        )

        async def _delayed_shutdown() -> None:
            nonlocal grace_task
            try:
                await asyncio.sleep(resolved_grace)
                if not ctx.room.remote_participants:
                    logger.info(
                        "Learner %s did not reconnect to room %s within %.1fs; shutting the agent job down",
                        identity,
                        room_name,
                        resolved_grace,
                    )
                    await _shutdown_context(ctx, reason="participant_disconnected")
                else:
                    logger.info(
                        "Learner reconnected to room %s during grace period; keeping job alive",
                        room_name,
                    )
            except asyncio.CancelledError:
                logger.debug("Cancelled disconnect grace shutdown for room %s", room_name)
            finally:
                if grace_task is asyncio.current_task():
                    grace_task = None

        try:
            asyncio.get_running_loop()
        except RuntimeError:
            _trigger_shutdown(ctx, "participant_disconnected")
            return

        grace_task = asyncio.create_task(_delayed_shutdown())

    return cancel_grace_timer


class LessonSessionGuard:
    """Tracks user turns on lesson/scenario sessions to cap runaway conversations (M8)."""

    def __init__(self, max_turns: int):
        self.max_turns = max(0, int(max_turns))
        self.user_turns = 0
        self.should_finish = False

    def record_turn(self, role: Optional[str]) -> bool:
        """Record a user/assistant turn. Returns True when the turn cap has been reached."""
        if self.max_turns <= 0 or role not in {"user", "assistant"}:
            return False
        if role == "user":
            self.user_turns += 1
            return False
        if self.user_turns >= self.max_turns:
            self.should_finish = True
            return True
        return False


class IdleSessionMonitor:
    """Shuts down a session if the learner stays silent past the inactivity timeout (M8)."""

    def __init__(
        self,
        ctx: Any,
        idle_timeout_seconds: float,
        session_id: Optional[int],
        room_name: str,
        clock: Callable[[], float] = time.monotonic,
    ):
        self.ctx = ctx
        self.idle_timeout_seconds = max(0.0, float(idle_timeout_seconds))
        self.session_id = session_id
        self.room_name = room_name
        self._clock = clock
        self.last_activity = self._clock()

    def touch(self) -> None:
        """Record learner activity to reset the inactivity window."""
        self.last_activity = self._clock()

    async def run(self) -> None:
        if self.idle_timeout_seconds <= 0:
            return
        try:
            while True:
                elapsed = self._clock() - self.last_activity
                remaining = self.idle_timeout_seconds - elapsed
                if remaining <= 0:
                    logger.warning(
                        "Learner inactive for %.1fs (VOICE_IDLE_TIMEOUT_SECONDS). "
                        "Shutting down session_id=%s, room=%s",
                        self.idle_timeout_seconds,
                        self.session_id,
                        self.room_name,
                    )
                    await _shutdown_context(self.ctx, reason="learner_idle_timeout")
                    return
                await asyncio.sleep(remaining)
        except asyncio.CancelledError:
            pass
        except Exception as idle_exc:
            logger.warning("Error during learner idle timeout shutdown: %s", idle_exc)


def _truncate_chat_ctx(chat_ctx: Any, max_items: int) -> Any:
    """Keep system/developer instructions plus at most `max_items` recent conversation items."""
    if chat_ctx is None or max_items <= 0:
        return chat_ctx

    if hasattr(chat_ctx, "truncate") and callable(chat_ctx.truncate):
        target = chat_ctx.copy() if hasattr(chat_ctx, "copy") and callable(chat_ctx.copy) else chat_ctx
        try:
            result = target.truncate(max_items=max_items)
            return result if result is not None else target
        except Exception as exc:
            logger.debug("ChatContext.truncate failed; using untruncated context: %s", exc)
            return chat_ctx

    items = getattr(chat_ctx, "items", None)
    if isinstance(items, list):
        system_items = [
            item for item in items if getattr(item, "role", None) in {"system", "developer"}
        ]
        other_items = [
            item for item in items if getattr(item, "role", None) not in {"system", "developer"}
        ]
        if len(other_items) > max_items:
            chat_ctx.items = system_items + other_items[-max_items:]
    return chat_ctx


def _build_agent(instructions: str, max_history_messages: Optional[int] = None) -> Any:
    """
    Construct the LiveKit `Agent`, wrapping `tts_node` to strip simple Markdown
    markers before TTS synthesis and `llm_node` to bound chat history growth
    when `Agent` is a real SDK class.
    """
    resolved_max_history = (
        int(max_history_messages)
        if max_history_messages is not None
        else _env_int("VOICE_MAX_HISTORY_MESSAGES", VOICE_MAX_HISTORY_MESSAGES)
    )
    if isinstance(Agent, type) and (hasattr(Agent, "tts_node") or hasattr(Agent, "llm_node")):
        class _MarkdownSanitizingAgent(Agent):  # type: ignore[misc,valid-type]
            if hasattr(Agent, "tts_node"):
                def tts_node(self, text: Any, model_settings: Any) -> Any:
                    return super().tts_node(strip_markdown_stream(text), model_settings)

            if hasattr(Agent, "llm_node"):
                def llm_node(self, chat_ctx: Any, tools: Any, model_settings: Any) -> Any:
                    bounded_ctx = _truncate_chat_ctx(chat_ctx, resolved_max_history)
                    return super().llm_node(bounded_ctx, tools, model_settings)

        return _MarkdownSanitizingAgent(instructions=instructions)
    return Agent(instructions=instructions)


def _subscribe_turn_metrics(session: Any, tracker: TurnMetricsTracker) -> None:
    """
    Feed the tracker from the session's events.

    NOTE: livekit-agents 1.8.4 logs a deprecation notice recommending
    session_usage_updated for token usage and ChatMessage.metrics for per-turn
    latency (Finding 7). We intentionally retain @session.on("metrics_collected") because:
    1) session_usage_updated only tracks token counts/billing, not stage latencies.
    2) ChatMessage.metrics['e2e_latency'] is only attached to assistant ChatMessage
       after full audio playout completes (agent_activity.py wait_for_playout),
       which occurs seconds later and cannot provide telemetry at the first TTS chunk
       (plan §5 / README decision 32), nor during fallback timeouts or interruptions.
    3) metrics_collected continues to be emitted synchronously during the turn
       for EOUMetrics, LLMMetrics, and TTSMetrics with correlated speech_ids.
    """
    if not hasattr(session, "on"):
        return

    @session.on("metrics_collected")
    def _on_metrics_collected(ev: Any):
        try:
            m = getattr(ev, "metrics", ev)
            if HAS_METRICS and metrics is not None and hasattr(metrics, "log_metrics"):
                try:
                    metrics.log_metrics(m)
                except Exception:
                    pass
            tracker.handle_metric(m)
        except Exception as exc:
            logger.warning("Error processing collected metric: %s", exc)

    def _on_user_speech_event(item_or_event: Any):
        try:
            transcript = extract_user_transcript(item_or_event)
            if transcript:
                tracker.on_user_speech(transcript)
        except Exception as exc:
            logger.debug("Error reading user speech event: %s", exc)

    for event_name in (
        "conversation_item_added",
        "user_input_transcribed",
        "user_speech_committed",
    ):
        session.on(event_name)(_on_user_speech_event)


# A TTS provider reports `TTSMetrics` only after the reply has been synthesized,
# not on its first audio chunk: Deepgram Aura lands about 3.3 s into a six-second
# reply. The tracker's default two-second flush would send the turn before that
# metric exists, and the TTS stage would silently drop out of the latency record.
# Five seconds covers the observed synthesis; the drain timeout matches the
# `_post_internal` retry budget (3 attempts * 5 s + backoff) so a retried final
# turn report is not cancelled mid-flight when the room closes.
TURN_FLUSH_DELAY_SECONDS = 5.0
TURN_DRAIN_TIMEOUT_SECONDS = 16.0


async def entrypoint(ctx: JobContext):
    room_name = getattr(getattr(ctx, "room", None), "name", None) or "unknown"
    logger.info("Starting voice agent job for room: %s", room_name)

    # 1. Parse metadata passed from Laravel's StartVoiceSession (App\Voice\StartVoiceSession)
    metadata = _decode_metadata(ctx)
    session_id = _session_id_from(metadata)
    kind = str(metadata.get("kind") or "lesson")
    default_topic = "CEFR assessment" if kind == "assessment" else "General practice"
    grammar_point = str(metadata.get("grammar_point") or default_topic)
    target_language = str(metadata.get("target_language") or "en")

    async def _handle_session_error(
        exc: Exception, reason: str, message: str, *args: Any, exc_info: bool = False
    ) -> None:
        logger.error(message, *args, exc_info=exc_info)
        await report_session_failure(session_id, reason)

    connected = False
    cancel_disconnect_grace: Callable[[], None] = lambda: None

    try:
        # 2. Connect worker to LiveKit room
        # This announces participant kind=AGENT to the room, which unblocks StartVoiceSession
        try:
            auto_sub = getattr(AutoSubscribe, "AUDIO_ONLY", None)
            await ctx.connect(auto_subscribe=auto_sub)
            connected = True
            logger.info("Agent successfully connected to room %s as AGENT", room_name)
        except Exception as exc:
            await _handle_session_error(
                exc, "agent_error", "Failed to connect to LiveKit room %s: %s", room_name, exc
            )
            await close_http_session()
            return

        # 3. Instantiate voice pipeline components
        vad = await _initialize(
            lambda: _load_vad(ctx), "agent_error", "Failed to load VAD: %s", _handle_session_error
        )
        if vad is _FAILED:
            await _shutdown_context(ctx, reason="agent_error")
            await close_http_session()
            return

        stt = await _initialize(
            lambda: create_stt(metadata), "stt_failed", "Failed to initialize STT: %s", _handle_session_error
        )
        if stt is _FAILED:
            await _shutdown_context(ctx, reason="stt_failed")
            await close_http_session()
            return

        llm_instance = await _initialize(
            create_llm, "llm_failed", "Failed to initialize LLM: %s", _handle_session_error
        )
        if llm_instance is _FAILED:
            await _shutdown_context(ctx, reason="llm_failed")
            await close_http_session()
            return

        tts = await _initialize(
            lambda: create_tts(metadata), "tts_failed", "Failed to initialize TTS: %s", _handle_session_error
        )
        if tts is _FAILED:
            await _shutdown_context(ctx, reason="tts_failed")
            await close_http_session()
            return

        instructions = build_system_prompt(metadata)

        # 4. Run session
        duration_task: Optional[asyncio.Task] = None
        idle_task: Optional[asyncio.Task] = None
        completion_task: Optional[asyncio.Task] = None
        error_shutdown_task: Optional[asyncio.Task] = None
        unrecoverable_error_reported = False
        assessment_ctrl: Optional[AssessmentSessionController] = (
            AssessmentSessionController(
                session_id=session_id,
                max_turns=_assessment_max_turns(metadata),
            )
            if kind == "assessment"
            else None
        )
        lesson_guard: Optional[LessonSessionGuard] = (
            LessonSessionGuard(max_turns=_env_int("VOICE_MAX_TURNS", VOICE_MAX_TURNS))
            if kind != "assessment"
            else None
        )
        idle_timeout_seconds = _env_float("VOICE_IDLE_TIMEOUT_SECONDS", VOICE_IDLE_TIMEOUT_SECONDS)
        idle_monitor = IdleSessionMonitor(
            ctx=ctx,
            idle_timeout_seconds=idle_timeout_seconds,
            session_id=session_id,
            room_name=room_name,
        )
        try:
            max_session_seconds = _resolve_max_session_seconds(metadata)

            cancel_disconnect_grace = _register_participant_disconnect(ctx, room_name)

            if USE_AGENT_SESSION:
                logger.info("Using LiveKit AgentSession interface")
                agent_instance = _build_agent(instructions=instructions)
                session = AgentSession(
                    vad=vad,
                    stt=stt,
                    llm=llm_instance,
                    tts=tts,
                    turn_handling=build_turn_handling(),
                )

                tracker = TurnMetricsTracker(
                    session_id=session_id, flush_delay=TURN_FLUSH_DELAY_SECONDS
                )
                _subscribe_turn_metrics(session, tracker)

                if hasattr(session, "on"):
                    def _on_activity_event(item_or_event: Any) -> None:
                        if extract_user_transcript(item_or_event):
                            idle_monitor.touch()

                    for event_name in ("user_input_transcribed", "user_speech_committed"):
                        session.on(event_name)(_on_activity_event)

                    @session.on("error")
                    def _on_session_error(ev: Any) -> None:
                        nonlocal unrecoverable_error_reported, error_shutdown_task
                        is_recoverable, reason, err = _classify_session_error(
                            ev, stt=stt, llm=llm_instance, tts=tts
                        )
                        if is_recoverable:
                            logger.warning("Recoverable voice session error (%s): %s", reason, err)
                            return
                        if unrecoverable_error_reported:
                            return
                        unrecoverable_error_reported = True
                        logger.error("Unrecoverable voice session error (%s): %s", reason, err)

                        async def _fail_and_shutdown() -> None:
                            await report_session_failure(session_id, reason)
                            await _shutdown_context(ctx, reason=reason)

                        try:
                            asyncio.get_running_loop()
                            error_shutdown_task = asyncio.create_task(_fail_and_shutdown())
                        except RuntimeError:
                            pass

                    async def _finish_on_max_turns() -> None:
                        grace = _env_float(
                            "ASSESSMENT_COMPLETION_GRACE_SECONDS",
                            ASSESSMENT_COMPLETION_GRACE_SECONDS,
                        )
                        if grace > 0:
                            await asyncio.sleep(grace)
                        try:
                            await tracker.drain(timeout=TURN_DRAIN_TIMEOUT_SECONDS)
                        except Exception as exc:
                            logger.warning("Could not flush pending turn metrics: %s", exc)
                            tracker.close()
                        logger.info(
                            "Maximum voice session turns reached (%d). Shutting down session_id=%s, room=%s",
                            lesson_guard.max_turns if lesson_guard else 0,
                            session_id,
                            room_name,
                        )
                        await _shutdown_context(ctx, reason="max_turns_reached")

                    @session.on("conversation_item_added")
                    def _on_conversation_item(ev: Any) -> None:
                        nonlocal completion_task
                        role, text = _extract_conversation_item(ev)
                        if not role or not text:
                            return
                        if role == "user":
                            idle_monitor.touch()
                        if assessment_ctrl is not None:
                            if assessment_ctrl.record_turn(role, text) and (
                                completion_task is None or completion_task.done()
                            ):
                                completion_task = asyncio.create_task(_finish_assessment_after_playout())
                        elif lesson_guard is not None:
                            if lesson_guard.record_turn(role) and (
                                completion_task is None or completion_task.done()
                            ):
                                completion_task = asyncio.create_task(_finish_on_max_turns())

                if assessment_ctrl is not None and hasattr(session, "on"):
                    async def _finish_assessment_after_playout() -> None:
                        grace = _env_float(
                            "ASSESSMENT_COMPLETION_GRACE_SECONDS",
                            ASSESSMENT_COMPLETION_GRACE_SECONDS,
                        )
                        if grace > 0:
                            await asyncio.sleep(grace)
                        try:
                            await tracker.drain(timeout=TURN_DRAIN_TIMEOUT_SECONDS)
                        except Exception as exc:
                            logger.warning("Could not flush pending turn metrics: %s", exc)
                            tracker.close()
                        await assessment_ctrl.report_completion_once(reason="assessment_completed")
                        await _shutdown_context(ctx, reason="assessment_completed")

                async def _cleanup_tracker() -> None:
                    if duration_task and not duration_task.done():
                        duration_task.cancel()
                    if idle_task and not idle_task.done() and idle_task is not asyncio.current_task():
                        idle_task.cancel()
                    if completion_task and not completion_task.done() and completion_task is not asyncio.current_task():
                        completion_task.cancel()
                    cancel_disconnect_grace()
                    # Flush before closing: the room is already gone by the time
                    # shutdown callbacks run, and the turn still in flight is the
                    # last thing the learner said.
                    try:
                        await tracker.drain(timeout=TURN_DRAIN_TIMEOUT_SECONDS)
                    except Exception as exc:
                        logger.warning("Could not flush pending turn metrics: %s", exc)
                        tracker.close()
                    if assessment_ctrl is not None:
                        await assessment_ctrl.report_completion_once(
                            reason="assessment_session_ended"
                        )
                    if (
                        error_shutdown_task
                        and not error_shutdown_task.done()
                        and error_shutdown_task is not asyncio.current_task()
                    ):
                        try:
                            await asyncio.wait_for(asyncio.shield(error_shutdown_task), timeout=5.0)
                        except Exception as exc:
                            logger.debug("Error waiting for error shutdown task: %s", exc)
                    await close_http_session()

                if hasattr(ctx, "add_shutdown_callback"):
                    ctx.add_shutdown_callback(_cleanup_tracker)

                await session.start(room=ctx.room, agent=agent_instance)
                duration_task = asyncio.create_task(
                    _enforce_max_duration(ctx, max_session_seconds, session_id, room_name)
                )
                if idle_timeout_seconds > 0:
                    idle_task = asyncio.create_task(idle_monitor.run())

                await _wait_for_learner(ctx)

                # One text-to-speech call, no model in the loop: see build_greeting.
                greeting_text = strip_markdown_for_tts(build_greeting(metadata))
                if assessment_ctrl is not None:
                    assessment_ctrl.record_turn("assistant", greeting_text)
                tracker.set_greeting_active(True)
                try:
                    await session.say(greeting_text, allow_interruptions=True)
                finally:
                    tracker.set_greeting_active(False)
                    idle_monitor.touch()
            else:
                logger.info("Using LiveKit VoicePipelineAgent interface")
                pipeline_agent = VoicePipelineAgent(
                    vad=vad,
                    stt=stt,
                    llm=llm_instance,
                    tts=tts,
                )

                async def _cleanup_pipeline() -> None:
                    if duration_task and not duration_task.done():
                        duration_task.cancel()
                    if idle_task and not idle_task.done() and idle_task is not asyncio.current_task():
                        idle_task.cancel()
                    cancel_disconnect_grace()
                    await close_http_session()

                if hasattr(ctx, "add_shutdown_callback"):
                    ctx.add_shutdown_callback(_cleanup_pipeline)

                pipeline_agent.start(ctx.room)
                duration_task = asyncio.create_task(
                    _enforce_max_duration(ctx, max_session_seconds, session_id, room_name)
                )
                if idle_timeout_seconds > 0:
                    idle_task = asyncio.create_task(idle_monitor.run())

                await _wait_for_learner(ctx)
                await pipeline_agent.say(
                    strip_markdown_for_tts(build_greeting(metadata)),
                    allow_interruptions=True,
                )
                idle_monitor.touch()

        except Exception as exc:
            if duration_task and not duration_task.done():
                duration_task.cancel()
            if idle_task and not idle_task.done():
                idle_task.cancel()
            cancel_disconnect_grace()
            if not unrecoverable_error_reported:
                unrecoverable_error_reported = True
                await _handle_session_error(
                    exc, "agent_error", "Runtime error in voice agent session: %s", exc, exc_info=True
                )
            await _shutdown_context(ctx, reason="agent_error")
            await close_http_session()

    except Exception as unhandled_exc:
        # Capture any unhandled exception inside a job before the worker disconnects
        cancel_disconnect_grace()
        await _handle_session_error(
            unhandled_exc, "agent_error", "Unhandled exception in voice agent job: %s", unhandled_exc, exc_info=True
        )
        if connected:
            await _shutdown_context(ctx, reason="agent_error")
        await close_http_session()


__all__ = [
    "ASSESSMENT_COMPLETION_GRACE_SECONDS",
    "ASSESSMENT_MAX_SESSION_SECONDS",
    "AssessmentSessionController",
    "IdleSessionMonitor",
    "LessonSessionGuard",
    "PARTICIPANT_DISCONNECT_GRACE_SECONDS",
    "VOICE_IDLE_TIMEOUT_SECONDS",
    "VOICE_MAX_HISTORY_MESSAGES",
    "VOICE_MAX_SESSION_SECONDS",
    "VOICE_MAX_TURNS",
    "_truncate_chat_ctx",
    "_wait_for_learner",
    "entrypoint",
    "prewarm",
]
