"""
AI Language Coach — LiveKit voice agent worker.

This module is the entrypoint and the compatibility surface, not the
implementation. It used to be all three: one 1658-line file that imported the
SDK, read the environment, built the pipeline, measured turns, reported to the
backend and drove the call. Those responsibilities now live in the sibling
modules below; this file composes them, which is still what
`python agent.py start`, `import agent` and the image smoke check resolve to.

What each module owns:

    observability.py   the process-wide logger and the Sentry integration
    settings.py        how one setting is read from the environment
    livekit_compat.py  which SDK pieces are installed, and the API generation
    backend.py         how a failure and a finished turn reach Laravel
    turn_metrics.py    how a turn's latency is computed and shaped for the wire
    turn_tracker.py    when a turn is finished (the per-session state machine)
    speech.py          which recogniser and which voice, in the session language
    dialogue.py        which model answers, and how the request is shaped
    turn_handling.py   how end-of-turn is decided
    session.py         the order one voice session runs in, and its failure policy
    worker.py          the worker pool the deployment configured
"""

from urllib.parse import urlparse

if __package__:  # imported as `agent.agent` (repo-root tooling, the benchmarks)
    from . import observability, settings
else:  # run as a flat script: `python agent.py start` (the container layout)
    import observability
    import settings

# Initialise Sentry as early as possible so startup errors reach Sentry: after
# `settings` has loaded a local .env (that file may carry SENTRY_DSN) and before
# the SDK shims below are imported, exactly as the single-module version did.
# If SENTRY_DSN is unset, this is an immediate no-op.
observability.init_sentry()

if __package__:
    from . import (
        backend,
        dialogue,
        livekit_compat,
        prompts,
        session,
        speech,
        turn_handling,
        turn_metrics,
        turn_tracker,
        worker,
    )
else:
    import backend
    import dialogue
    import livekit_compat
    import prompts
    import session
    import speech
    import turn_handling
    import turn_metrics
    import turn_tracker
    import worker

# The names below lived in this module for the whole life of the project, and the
# test suite, the benchmarks and the image smoke check import them from here.
# They are bindings to the implementations above, not copies of them:
# `agent.create_stt` *is* `speech.create_stt`. What this facade does not do is
# make them the seam a test should patch — a module's own globals are where a
# function looks a name up, so `session.create_stt` is the seam that decides what
# `entrypoint` actually calls.

logger = observability.logger
init_sentry = observability.init_sentry
set_session_tags = observability.set_session_tags
capture_exception = observability.capture_exception
scrub_event = observability.scrub_event
is_sentry_enabled = observability.is_sentry_enabled

_env_num = settings._env_num
_env_int = settings._env_int
_env_float = settings._env_float
_env_str = settings._env_str
_env_bool = settings._env_bool
_env_per_language = settings._env_per_language

LANGUAGE_NAMES = prompts.LANGUAGE_NAMES
_language_code = prompts._language_code
build_greeting = prompts.build_greeting
build_system_prompt = prompts.build_system_prompt

_InternalResponse = backend._InternalResponse
_post_internal = backend._post_internal
report_session_complete = backend.report_session_complete
report_session_failure = backend.report_session_failure
report_session_turn = backend.report_session_turn

to_ms = turn_metrics.to_ms
extract_user_transcript = turn_metrics.extract_user_transcript
compute_total_turnaround = turn_metrics.compute_total_turnaround
build_turn_payload = turn_metrics.build_turn_payload
build_cloudwatch_turn_log = turn_metrics.build_cloudwatch_turn_log
extract_metric_info = turn_metrics.extract_metric_info

TurnMetricsTracker = turn_tracker.TurnMetricsTracker

CARTESIA_VOICES = speech.CARTESIA_VOICES
DEEPGRAM_AURA_VOICES = speech.DEEPGRAM_AURA_VOICES
OPENAI_VOICES = speech.OPENAI_VOICES
create_stt = speech.create_stt
create_tts = speech.create_tts

KNOWN_DIALOGUE_PROVIDERS = dialogue.KNOWN_DIALOGUE_PROVIDERS
SLOW_DIALOGUE_PROVIDERS = dialogue.SLOW_DIALOGUE_PROVIDERS
ALLOW_SLOW_DIALOGUE_ENV = dialogue.ALLOW_SLOW_DIALOGUE_ENV
LLM_REASONING_EFFORT_ENV = dialogue.LLM_REASONING_EFFORT_ENV
LLM_MAX_COMPLETION_TOKENS_ENV = dialogue.LLM_MAX_COMPLETION_TOKENS_ENV
assert_dialogue_provider_is_suitable = dialogue.assert_dialogue_provider_is_suitable
_reasoning_effort_for = dialogue._reasoning_effort_for
create_llm = dialogue.create_llm

build_turn_handling = turn_handling.build_turn_handling

VOICE_MAX_SESSION_SECONDS = session.VOICE_MAX_SESSION_SECONDS
VOICE_IDLE_TIMEOUT_SECONDS = session.VOICE_IDLE_TIMEOUT_SECONDS
VOICE_MAX_HISTORY_MESSAGES = session.VOICE_MAX_HISTORY_MESSAGES
VOICE_MAX_TURNS = session.VOICE_MAX_TURNS
_wait_for_learner = session._wait_for_learner
entrypoint = session.entrypoint
prewarm = session.prewarm

# Committed local-dev defaults from backend/config/dev-defaults.php.
# Refused at worker startup whenever APP_ENV=production (M9).
_DEV_DEFAULT_LIVEKIT_API_SECRET = "99fed3cd67e98cae5fa57a9aec3818d317f5e8a54f67c87e"
_DEV_DEFAULT_VOICE_INTERNAL_SECRET = "82cba8627ffb6407e152a3baa17f586b85f213cacb9b55b9"


def assert_production_config() -> None:
    """Refuse to start in production with missing/dev-default secrets or an invalid backend URL (M9)."""
    app_env = (_env_str("APP_ENV", "") or "").lower()
    if app_env != "production":
        return

    violations = []

    voice_secret = _env_str("VOICE_INTERNAL_SECRET", "") or ""
    if not voice_secret:
        violations.append("VOICE_INTERNAL_SECRET must be set in production")
    elif voice_secret == _DEV_DEFAULT_VOICE_INTERNAL_SECRET:
        violations.append("VOICE_INTERNAL_SECRET must not use the committed dev default in production")

    livekit_secret = _env_str("LIVEKIT_API_SECRET", "") or ""
    if not livekit_secret:
        violations.append("LIVEKIT_API_SECRET must be set in production")
    elif livekit_secret == _DEV_DEFAULT_LIVEKIT_API_SECRET:
        violations.append("LIVEKIT_API_SECRET must not use the committed dev default in production")

    backend_url = _env_str("BACKEND_INTERNAL_URL", "") or ""
    if not backend_url:
        violations.append("BACKEND_INTERNAL_URL must be set in production")
    else:
        parsed = urlparse(backend_url)
        hostname = (parsed.hostname or "").lower()
        if parsed.scheme not in {"http", "https"} or not hostname:
            violations.append(
                f"BACKEND_INTERNAL_URL must be a valid http:// or https:// URL (got {backend_url!r})"
            )
        elif hostname == "host.docker.internal":
            violations.append(
                "BACKEND_INTERNAL_URL must not point to host.docker.internal in production"
            )

    if violations:
        raise RuntimeError(
            "Production startup sanity check failed: " + "; ".join(violations)
        )

# `WorkerOptions` is part of this module's surface because `build_worker_options`
# returns one and callers assert on the pool it describes; the SDK itself is
# imported, and its absence handled, in `livekit_compat`.
WorkerOptions = livekit_compat.WorkerOptions
build_worker_options = worker.build_worker_options


def main() -> None:
    """Register the worker with LiveKit and run the pool the deployment configured."""
    init_sentry()
    assert_production_config()
    agent_name = _env_str("VOICE_AGENT_NAME", "ai-language-coach")
    logger.info("Registering LiveKit worker with agent_name='%s'", agent_name)
    livekit_compat.cli.run_app(build_worker_options())


if __name__ == "__main__":
    main()
