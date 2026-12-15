"""Security hardening unit tests for H2, M8, and M9 in the voice agent."""

import asyncio
import json
import os
import sys
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import AsyncMock, MagicMock, patch

AGENT_DIR = Path(__file__).resolve().parent
if str(AGENT_DIR) not in sys.path:
    sys.path.insert(0, str(AGENT_DIR))

import agent  # noqa: E402
import backend  # noqa: E402
import session  # noqa: E402


class TestLessonScenarioMaxDuration(unittest.TestCase):
    """H2: lesson/scenario sessions honor max_duration_sec clamped to [1, VOICE_MAX_SESSION_SECONDS]."""

    def test_honors_max_duration_sec_for_lesson_and_scenario(self):
        with patch.dict(os.environ, {"VOICE_MAX_SESSION_SECONDS": "900"}, clear=False):
            self.assertEqual(
                session._resolve_max_session_seconds({"kind": "lesson", "max_duration_sec": 180}),
                180.0,
            )
            self.assertEqual(
                session._resolve_max_session_seconds({"kind": "scenario", "max_duration_sec": 240}),
                240.0,
            )

    def test_clamps_max_duration_sec_to_valid_bounds(self):
        with patch.dict(os.environ, {"VOICE_MAX_SESSION_SECONDS": "900"}, clear=False):
            self.assertEqual(
                session._resolve_max_session_seconds({"kind": "lesson", "max_duration_sec": 9999}),
                900.0,
            )
            self.assertEqual(
                session._resolve_max_session_seconds({"kind": "scenario", "max_duration_sec": 0.25}),
                1.0,
            )
            self.assertEqual(
                session._resolve_max_session_seconds({"kind": "lesson", "max_duration_sec": 0}),
                900.0,
            )
            self.assertEqual(
                session._resolve_max_session_seconds({"kind": "lesson", "max_duration_sec": "bad"}),
                900.0,
            )


class TestContextWindowAndTurnCap(unittest.TestCase):
    """M8: chat context truncation, turn cap guard, and learner idle timeout."""

    def test_truncate_chat_ctx_uses_copy_and_truncate_when_available(self):
        copied = MagicMock()
        copied.truncate.return_value = copied
        original = MagicMock()
        original.copy.return_value = copied

        result = session._truncate_chat_ctx(original, max_items=10)

        original.copy.assert_called_once()
        copied.truncate.assert_called_once_with(max_items=10)
        self.assertIs(result, copied)

    def test_truncate_chat_ctx_fallback_preserves_system_items(self):
        items = [SimpleNamespace(role="system", content="sys")] + [
            SimpleNamespace(role="user" if i % 2 == 0 else "assistant", content=f"m{i}")
            for i in range(10)
        ]
        chat_ctx = SimpleNamespace(items=items)

        result = session._truncate_chat_ctx(chat_ctx, max_items=4)

        self.assertEqual(len(result.items), 5)
        self.assertEqual(result.items[0].role, "system")
        self.assertEqual([m.content for m in result.items[1:]], ["m6", "m7", "m8", "m9"])

    def test_build_agent_wraps_llm_node_to_bound_history(self):
        seen = {}

        class _FakeBaseAgent:
            def __init__(self, instructions=""):
                self.instructions = instructions

            def tts_node(self, text, model_settings):
                return text

            def llm_node(self, chat_ctx, tools, model_settings):
                seen["items"] = list(chat_ctx.items)
                return "llm-stream"

        items = [SimpleNamespace(role="system", content="sys")] + [
            SimpleNamespace(role="user", content=f"u{i}") for i in range(8)
        ]
        chat_ctx = SimpleNamespace(items=items)

        with patch.object(session, "Agent", _FakeBaseAgent):
            built = session._build_agent(instructions="coach", max_history_messages=3)
            out = built.llm_node(chat_ctx, [], {})

        self.assertEqual(out, "llm-stream")
        self.assertEqual([m.content for m in seen["items"]], ["sys", "u5", "u6", "u7"])

    def test_lesson_session_guard_triggers_after_max_turns(self):
        guard = session.LessonSessionGuard(max_turns=2)
        self.assertFalse(guard.record_turn("user"))
        self.assertFalse(guard.record_turn("assistant"))
        self.assertFalse(guard.record_turn("user"))
        self.assertTrue(guard.record_turn("assistant"))
        self.assertTrue(guard.should_finish)

    def test_idle_session_monitor_shuts_down_after_inactivity(self):
        ctx = MagicMock()
        ctx.shutdown = MagicMock()
        monitor = session.IdleSessionMonitor(
            ctx=ctx,
            idle_timeout_seconds=0.02,
            session_id=77,
            room_name="lesson-77",
        )

        asyncio.run(monitor.run())
        ctx.shutdown.assert_called_once_with(reason="learner_idle_timeout")

    def test_entrypoint_lesson_shuts_down_on_idle_timeout(self):
        handlers = {}

        class _FakeAgentSession:
            def __init__(self, **kwargs):
                pass

            def on(self, event_name):
                def _decorator(fn):
                    handlers.setdefault(event_name, []).append(fn)
                    return fn
                return _decorator

            async def start(self, room=None, agent=None):
                return None

            async def say(self, text, allow_interruptions=True):
                return None

        ctx = MagicMock()
        ctx.room = MagicMock()
        ctx.room.name = "lesson-idle"
        ctx.room.remote_participants = {}
        ctx.job = MagicMock()
        ctx.job.metadata = json.dumps(
            {
                "session_id": 88,
                "room_name": "lesson-idle",
                "kind": "lesson",
                "target_language": "en",
            }
        )
        ctx.connect = AsyncMock()
        ctx.wait_for_participant = AsyncMock()
        ctx.shutdown = MagicMock()
        shutdown_callbacks = []
        ctx.add_shutdown_callback = lambda cb: shutdown_callbacks.append(cb)

        async def _run():
            with (
                patch.dict(os.environ, {"VOICE_IDLE_TIMEOUT_SECONDS": "0.03"}, clear=False),
                patch.object(session, "USE_AGENT_SESSION", True),
                patch.object(session, "Agent", MagicMock()),
                patch.object(session, "AgentSession", _FakeAgentSession),
                patch.object(session, "_load_vad", return_value=MagicMock()),
                patch.object(session, "create_stt", return_value=MagicMock()),
                patch.object(session, "create_llm", return_value=MagicMock()),
                patch.object(session, "create_tts", return_value=MagicMock()),
                patch.object(session, "build_turn_handling", return_value=MagicMock()),
            ):
                await session.entrypoint(ctx)
                await asyncio.sleep(0.08)
                ctx.shutdown.assert_called_with(reason="learner_idle_timeout")
                for cb in shutdown_callbacks:
                    await cb()

        asyncio.run(_run())


class TestProductionStartupGuardAndRedirects(unittest.TestCase):
    """M9: disable redirects on internal API client and guard production startup config."""

    def test_post_internal_disables_redirects(self):
        captured_kwargs = {}

        class _FakeResp:
            status = 200

            async def text(self):
                return '{"ok": true}'

            async def json(self):
                return {"ok": True}

        class _FakeCM:
            async def __aenter__(self):
                return _FakeResp()

            async def __aexit__(self, exc_type, exc, tb):
                return False

        class _FakeSession:
            closed = False

            def post(self, url, **kwargs):
                captured_kwargs["url"] = url
                captured_kwargs.update(kwargs)
                return _FakeCM()

        fake_aiohttp = MagicMock()
        fake_aiohttp.ClientTimeout = MagicMock(return_value=5)

        with (
            patch.dict(
                os.environ,
                {
                    "VOICE_INTERNAL_SECRET": "prod-secret-value",
                    "BACKEND_INTERNAL_URL": "https://backend.internal",
                },
                clear=False,
            ),
            patch.object(backend, "aiohttp", fake_aiohttp),
            patch.object(backend, "_get_http_session", return_value=_FakeSession()),
        ):
            res = asyncio.run(backend._post_internal("/api/internal/sessions/1/fail", {"reason": "agent_error"}))

        self.assertIsNotNone(res)
        self.assertIs(captured_kwargs["allow_redirects"], False)

    def test_assert_production_config_noop_outside_production(self):
        with patch.dict(os.environ, {"APP_ENV": "local"}, clear=True):
            agent.assert_production_config()

        with patch.dict(os.environ, {}, clear=True):
            agent.assert_production_config()

    def _valid_prod_env(self):
        return {
            "APP_ENV": "production",
            "VOICE_INTERNAL_SECRET": "prod-only-voice-secret-1234567890",
            "LIVEKIT_URL": "wss://livekit.kirie.example",
            "LIVEKIT_API_KEY": "prod-livekit-key",
            "LIVEKIT_API_SECRET": "prod-only-livekit-secret-1234567890",
            "BACKEND_INTERNAL_URL": "https://api.kirie.internal",
            "DEEPGRAM_API_KEY": "dg-prod-key",
            "GROQ_API_KEY": "gsk-prod-key",
        }

    def test_assert_production_config_passes_with_valid_production_settings(self):
        with patch.dict(os.environ, self._valid_prod_env(), clear=True):
            agent.assert_production_config()

    def test_assert_production_config_rejects_dev_defaults_and_docker_host(self):
        env = {
            **self._valid_prod_env(),
            "VOICE_INTERNAL_SECRET": agent._DEV_DEFAULT_VOICE_INTERNAL_SECRET,
            "LIVEKIT_API_KEY": "devkey",
            "LIVEKIT_API_SECRET": agent._DEV_DEFAULT_LIVEKIT_API_SECRET,
            "BACKEND_INTERNAL_URL": "http://host.docker.internal:8000",
        }
        with patch.dict(os.environ, env, clear=True):
            with self.assertRaises(RuntimeError) as raised:
                agent.assert_production_config()

        msg = str(raised.exception)
        self.assertIn("VOICE_INTERNAL_SECRET", msg)
        self.assertIn("LIVEKIT_API_KEY", msg)
        self.assertIn("LIVEKIT_API_SECRET", msg)
        self.assertIn("host.docker.internal", msg)

    def test_assert_production_config_rejects_missing_secrets_and_invalid_url(self):
        env = {
            "APP_ENV": "production",
            "VOICE_INTERNAL_SECRET": "",
            "LIVEKIT_URL": "",
            "LIVEKIT_API_KEY": "",
            "LIVEKIT_API_SECRET": "   ",
            "BACKEND_INTERNAL_URL": "ftp://invalid.internal",
        }
        with patch.dict(os.environ, env, clear=True):
            with self.assertRaises(RuntimeError) as raised:
                agent.assert_production_config()

        msg = str(raised.exception)
        self.assertIn("VOICE_INTERNAL_SECRET", msg)
        self.assertIn("LIVEKIT_URL", msg)
        self.assertIn("LIVEKIT_API_KEY", msg)
        self.assertIn("LIVEKIT_API_SECRET", msg)
        self.assertIn("BACKEND_INTERNAL_URL", msg)
        self.assertIn("DEEPGRAM_API_KEY", msg)
        self.assertIn("No dialogue LLM is configured", msg)

    def test_assert_production_config_rejects_loopback_backend_and_slow_llm(self):
        for loopback_url in ("http://localhost:8000", "http://127.0.0.1:8000"):
            env = {
                **self._valid_prod_env(),
                "BACKEND_INTERNAL_URL": loopback_url,
            }
            env.pop("GROQ_API_KEY", None)
            env["DEEPSEEK_API_KEY"] = "sk-deepseek"
            with patch.dict(os.environ, env, clear=True):
                with self.assertRaises(RuntimeError) as raised:
                    agent.assert_production_config()
            msg = str(raised.exception)
            self.assertIn("BACKEND_INTERNAL_URL", msg)
            self.assertIn("latency budget", msg)


class TestSessionRuntimeErrorAndDrain(unittest.TestCase):
    """Runtime @session.on('error') reporting, drain budget, and disconnect shutdown."""

    def test_turn_drain_timeout_covers_internal_retry_budget(self):
        self.assertGreaterEqual(session.TURN_DRAIN_TIMEOUT_SECONDS, 16.0)

    def test_entrypoint_session_error_reports_fail_and_shuts_down_on_unrecoverable_error(self):
        for component_key, expected_reason in (
            ("stt", "stt_failed"),
            ("llm", "llm_failed"),
            ("tts", "tts_failed"),
        ):
            handlers = {}

            class _FakeAgentSession:
                def __init__(self, **kwargs):
                    pass

                def on(self, event_name):
                    def _decorator(fn):
                        handlers.setdefault(event_name, []).append(fn)
                        return fn
                    return _decorator

                async def start(self, room=None, agent=None):
                    return None

                async def say(self, text, allow_interruptions=True):
                    return None

            stt_obj = object()
            llm_obj = object()
            tts_obj = object()
            source_obj = {"stt": stt_obj, "llm": llm_obj, "tts": tts_obj}[component_key]

            ctx = MagicMock()
            ctx.room = MagicMock()
            ctx.room.name = f"lesson-err-{component_key}"
            ctx.room.remote_participants = {"learner": SimpleNamespace(identity="learner")}
            ctx.job = MagicMock()
            ctx.job.metadata = json.dumps({"session_id": 91, "room_name": ctx.room.name, "kind": "lesson"})
            ctx.connect = AsyncMock()
            ctx.wait_for_participant = AsyncMock()
            ctx.shutdown = MagicMock()
            shutdown_callbacks = []
            ctx.add_shutdown_callback = lambda cb: shutdown_callbacks.append(cb)

            async def _run():
                with (
                    patch.object(session, "USE_AGENT_SESSION", True),
                    patch.object(session, "Agent", MagicMock()),
                    patch.object(session, "AgentSession", _FakeAgentSession),
                    patch.object(session, "_load_vad", return_value=MagicMock()),
                    patch.object(session, "create_stt", return_value=stt_obj),
                    patch.object(session, "create_llm", return_value=llm_obj),
                    patch.object(session, "create_tts", return_value=tts_obj),
                    patch.object(session, "build_turn_handling", return_value=MagicMock()),
                    patch.object(session, "report_session_failure", new_callable=AsyncMock) as mock_fail,
                ):
                    await session.entrypoint(ctx)
                    err_handler = handlers["error"][0]

                    # Recoverable errors must not terminate the live session.
                    err_handler(SimpleNamespace(source=source_obj, error=RuntimeError("transient"), recoverable=True))
                    await asyncio.sleep(0)
                    mock_fail.assert_not_awaited()
                    ctx.shutdown.assert_not_called()

                    # Unrecoverable error triggers /fail and shutdown once.
                    err_handler(SimpleNamespace(source=source_obj, error=RuntimeError("fatal"), recoverable=False))
                    err_handler(SimpleNamespace(source=source_obj, error=RuntimeError("duplicate"), recoverable=False))
                    await asyncio.sleep(0.02)

                    mock_fail.assert_awaited_once_with(91, expected_reason)
                    ctx.shutdown.assert_called_once_with(reason=expected_reason)

                    for cb in shutdown_callbacks:
                        await cb()

            asyncio.run(_run())

    def test_immediate_participant_disconnect_uses_async_shutdown_without_error(self):
        ctx = MagicMock()
        ctx.room = MagicMock()
        ctx.room.remote_participants = {}
        ctx.shutdown = MagicMock()
        handlers = {}

        def fake_on(event_name):
            def _decorator(fn):
                handlers[event_name] = fn
                return fn
            return _decorator

        ctx.room.on = MagicMock(side_effect=fake_on)

        async def _run():
            session._register_participant_disconnect(ctx, "room-now", grace_seconds=0.0)
            handlers["participant_disconnected"](SimpleNamespace(identity="learner-1"))
            await asyncio.sleep(0.01)
            ctx.shutdown.assert_called_once_with(reason="participant_disconnected")

        asyncio.run(_run())


if __name__ == "__main__":
    unittest.main()
