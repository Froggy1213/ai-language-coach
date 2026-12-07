"""Unit tests for adaptive voice placement interview (kind='assessment')."""

import asyncio
import json
import os
import sys
import unittest
from pathlib import Path
from unittest.mock import AsyncMock, MagicMock, patch

AGENT_DIR = Path(__file__).resolve().parent
if str(AGENT_DIR) not in sys.path:
    sys.path.insert(0, str(AGENT_DIR))

import backend  # noqa: E402
import prompts  # noqa: E402
import session  # noqa: E402


class _FakeAsyncContextManager:
    def __init__(self, response):
        self._response = response

    async def __aenter__(self):
        return self._response

    async def __aexit__(self, exc_type, exc, tb):
        return False


class _FakeHttpResponse:
    def __init__(self, status: int, text: str = "", json_data=None):
        self.status = status
        self._text = text
        self._json_data = json_data

    async def text(self):
        return self._text

    async def json(self):
        if self._json_data is None:
            raise ValueError("no json")
        return self._json_data


class _FakeHttpSession:
    def __init__(self, outcomes):
        self._outcomes = list(outcomes)
        self.calls = []
        self.closed = False

    def post(self, url, json=None, headers=None, timeout=None, allow_redirects=None):
        self.calls.append(
            {
                "url": url,
                "json": json,
                "headers": headers,
                "allow_redirects": allow_redirects,
            }
        )
        outcome = self._outcomes.pop(0)
        if isinstance(outcome, BaseException):
            raise outcome
        return _FakeAsyncContextManager(outcome)

    async def close(self):
        self.closed = True


class TestAssessmentStreamStripping(unittest.TestCase):
    def test_strip_markdown_stream_strips_split_assessment_sentinel(self):
        async def _chunks():
            yield "Thanks for chatting! "
            yield "Your level is ready. [ASSESS"
            yield "MENT_COMPLETE]"

        async def _collect():
            out = []
            async for chunk in prompts.strip_markdown_stream(_chunks()):
                out.append(chunk)
            return "".join(out)

        result = asyncio.run(_collect())
        self.assertNotIn(prompts.ASSESSMENT_COMPLETE_TOKEN, result)
        self.assertEqual(result.strip(), "Thanks for chatting! Your level is ready.")


class TestReportSessionComplete(unittest.TestCase):
    def setUp(self):
        asyncio.run(backend.close_http_session())

    def tearDown(self):
        asyncio.run(backend.close_http_session())

    def test_returns_false_when_session_id_or_secret_missing(self):
        with patch.dict(os.environ, {"VOICE_INTERNAL_SECRET": ""}, clear=False):
            self.assertFalse(asyncio.run(backend.report_session_complete(None, {"user_turns": 3})))
            self.assertFalse(asyncio.run(backend.report_session_complete(42, {"user_turns": 3})))

    def test_posts_complete_payload_and_returns_true_on_200(self):
        fake_http = _FakeHttpSession([_FakeHttpResponse(200, '{"ok": true}', {"ok": True})])
        fake_aiohttp = MagicMock()
        fake_aiohttp.ClientTimeout = MagicMock(return_value=5)
        payload = {"reason": "assessment_completed", "user_turns": 4, "duration_sec": 95, "transcript": []}

        with (
            patch.dict(
                os.environ,
                {"VOICE_INTERNAL_SECRET": "test-secret", "BACKEND_INTERNAL_URL": "http://backend:8000"},
                clear=False,
            ),
            patch.object(backend, "aiohttp", fake_aiohttp),
            patch.object(backend, "_get_http_session", return_value=fake_http),
        ):
            ok = asyncio.run(backend.report_session_complete(99, payload))

        self.assertTrue(ok)
        self.assertEqual(len(fake_http.calls), 1)
        self.assertEqual(fake_http.calls[0]["url"], "http://backend:8000/api/internal/sessions/99/complete")
        self.assertEqual(fake_http.calls[0]["json"], payload)
        self.assertEqual(fake_http.calls[0]["headers"]["X-Internal-Secret"], "test-secret")
        self.assertIs(fake_http.calls[0]["allow_redirects"], False)

    def test_does_not_retry_on_422(self):
        fake_http = _FakeHttpSession([_FakeHttpResponse(422, "Invalid")])
        fake_aiohttp = MagicMock()
        fake_aiohttp.ClientTimeout = MagicMock(return_value=5)
        with (
            patch.dict(os.environ, {"VOICE_INTERNAL_SECRET": "test-secret"}, clear=False),
            patch.object(backend, "aiohttp", fake_aiohttp),
            patch.object(backend, "_get_http_session", return_value=fake_http),
        ):
            ok = asyncio.run(backend.report_session_complete(99, {"user_turns": 1}))

        self.assertFalse(ok)
        self.assertEqual(len(fake_http.calls), 1)

    def test_retries_on_500_then_succeeds(self):
        fake_http = _FakeHttpSession(
            [_FakeHttpResponse(500, "err"), _FakeHttpResponse(200, '{"ok": true}', {"ok": True})]
        )
        fake_aiohttp = MagicMock()
        fake_aiohttp.ClientTimeout = MagicMock(return_value=5)
        with (
            patch.dict(os.environ, {"VOICE_INTERNAL_SECRET": "test-secret"}, clear=False),
            patch.object(backend, "aiohttp", fake_aiohttp),
            patch.object(backend, "_get_http_session", return_value=fake_http),
            patch.object(backend, "TURN_REPORT_RETRY_BASE_DELAY", 0.0),
        ):
            ok = asyncio.run(backend.report_session_complete(99, {"user_turns": 3}))

        self.assertTrue(ok)
        self.assertEqual(len(fake_http.calls), 2)

    def test_never_raises_on_network_error(self):
        fake_http = _FakeHttpSession([RuntimeError("down"), RuntimeError("down"), RuntimeError("down")])
        fake_aiohttp = MagicMock()
        fake_aiohttp.ClientTimeout = MagicMock(return_value=5)
        with (
            patch.dict(os.environ, {"VOICE_INTERNAL_SECRET": "test-secret"}, clear=False),
            patch.object(backend, "aiohttp", fake_aiohttp),
            patch.object(backend, "_get_http_session", return_value=fake_http),
            patch.object(backend, "TURN_REPORT_RETRY_BASE_DELAY", 0.0),
        ):
            ok = asyncio.run(backend.report_session_complete(99, {"user_turns": 3}))

        self.assertFalse(ok)
        self.assertEqual(len(fake_http.calls), 3)


class TestAssessmentSessionController(unittest.TestCase):
    def test_resolve_max_session_seconds(self):
        self.assertEqual(session._resolve_max_session_seconds({"kind": "assessment"}), 150.0)
        self.assertEqual(
            session._resolve_max_session_seconds({"kind": "assessment", "max_duration_sec": 120}),
            120.0,
        )
        self.assertEqual(
            session._resolve_max_session_seconds({"kind": "assessment", "max_duration_sec": 999}),
            300.0,
        )
        self.assertEqual(
            session._resolve_max_session_seconds({"kind": "lesson"}),
            session.VOICE_MAX_SESSION_SECONDS,
        )

    def test_triggers_completion_on_sentinel_and_strips_from_transcript(self):
        ctrl = session.AssessmentSessionController(session_id=77, max_turns=5)
        self.assertFalse(ctrl.record_turn("assistant", "Hi! What do you do on weekends?"))
        self.assertFalse(ctrl.record_turn("user", "I usually play tennis."))
        self.assertTrue(
            ctrl.record_turn("assistant", "Thank you! Your level is ready. [ASSESSMENT_COMPLETE]")
        )
        self.assertEqual(ctrl.user_turns, 1)
        self.assertEqual(ctrl.transcript[-1]["text"], "Thank you! Your level is ready.")

    def test_triggers_completion_at_max_turns_without_sentinel(self):
        ctrl = session.AssessmentSessionController(session_id=77, max_turns=3)
        for i in range(3):
            self.assertFalse(ctrl.record_turn("user", f"Answer {i}"))
            done = ctrl.record_turn("assistant", f"Follow-up {i}")
            if i < 2:
                self.assertFalse(done)
            else:
                self.assertTrue(done)

    def test_report_completion_once_is_idempotent_and_skips_zero_turns(self):
        ctrl = session.AssessmentSessionController(session_id=77, max_turns=5)
        with patch.object(session, "report_session_complete", new=AsyncMock(return_value=True)) as mock_report:
            self.assertFalse(asyncio.run(ctrl.report_completion_once()))
            mock_report.assert_not_awaited()

            ctrl.record_turn("user", "I like cooking.")
            self.assertTrue(asyncio.run(ctrl.report_completion_once()))
            self.assertFalse(asyncio.run(ctrl.report_completion_once()))
            mock_report.assert_awaited_once()


class TestAssessmentEntrypointFlow(unittest.TestCase):
    def test_entrypoint_assessment_completes_and_shuts_down(self):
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
        ctx.room.name = "assessment-12"
        ctx.room.remote_participants = {}
        ctx.job = MagicMock()
        ctx.job.metadata = json.dumps(
            {
                "session_id": 12,
                "room_name": "assessment-12",
                "kind": "assessment",
                "target_language": "en",
                "max_turns": 3,
                "max_duration_sec": 150,
            }
        )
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
                patch.object(session, "create_stt", return_value=MagicMock()),
                patch.object(session, "create_llm", return_value=MagicMock()),
                patch.object(session, "create_tts", return_value=MagicMock()),
                patch.object(session, "build_turn_handling", return_value=MagicMock()),
                patch.object(session, "ASSESSMENT_COMPLETION_GRACE_SECONDS", 0.0),
                patch.object(session, "report_session_complete", new=AsyncMock(return_value=True)) as mock_complete,
            ):
                await session.entrypoint(ctx)

                # Simulate 1 user turn + closing assistant turn with sentinel
                user_item = MagicMock(role="user", text_content="I work as a designer in Tokyo.")
                assistant_item = MagicMock(
                    role="assistant",
                    text_content="Thanks for chatting! Your level is being calculated. [ASSESSMENT_COMPLETE]",
                )
                for fn in handlers.get("conversation_item_added", []):
                    fn(MagicMock(item=user_item))
                for fn in handlers.get("conversation_item_added", []):
                    fn(MagicMock(item=assistant_item))

                # Let scheduled completion task run
                await asyncio.sleep(0.05)

                mock_complete.assert_awaited_once()
                call_args = mock_complete.call_args
                self.assertEqual(call_args.args[0], 12)
                self.assertEqual(call_args.args[1]["user_turns"], 1)
                self.assertEqual(call_args.args[1]["reason"], "assessment_completed")
                self.assertEqual(len(call_args.args[1]["transcript"]), 3)  # greeting + user + closing
                ctx.shutdown.assert_called_with(reason="assessment_completed")

                for cb in shutdown_callbacks:
                    await cb()

        asyncio.run(_run())


if __name__ == "__main__":
    unittest.main()
