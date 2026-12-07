"""
Reporting to the internal Laravel API.

The backend is the record of what happened in a call, and the worker is not:
a learner leaving, a provider refusing a stream or a turn finishing only becomes
visible there through the two reports in this module. Both are best-effort — a
conversation must never be interrupted or held open by an unreachable backend —
so this is the one place that owns the internal secret, the URL and the retry
policy for it.
"""

import asyncio
import inspect
import json
import os
from typing import Any, Dict, NamedTuple, Optional

try:
    import aiohttp
except ImportError:
    aiohttp = None  # type: ignore

if __package__:  # imported as `agent.backend`
    from .observability import capture_exception, logger
else:  # run as a flat script: `python agent.py`, the container layout, the tests
    from observability import capture_exception, logger


TURN_REPORT_MAX_RETRIES = 2
TURN_REPORT_RETRY_BASE_DELAY = 0.25

_http_session: Optional[Any] = None
_http_session_loop: Optional[asyncio.AbstractEventLoop] = None
_http_session_aiohttp: Optional[Any] = None


def _get_http_session() -> Any:
    """
    Return the process/session-wide shared `aiohttp.ClientSession`, creating a
    new one when none exists, when it was closed, or when the event loop /
    `aiohttp` reference changed (such as across unit tests).
    """
    global _http_session, _http_session_loop, _http_session_aiohttp
    try:
        loop = asyncio.get_running_loop()
    except RuntimeError:
        loop = None

    if (
        _http_session is None
        or getattr(_http_session, "closed", False) is True
        or _http_session_loop is not loop
        or _http_session_aiohttp is not aiohttp
    ):
        _http_session = aiohttp.ClientSession()
        _http_session_loop = loop
        _http_session_aiohttp = aiohttp

    return _http_session


async def close_http_session() -> None:
    """Close and clear the shared `aiohttp.ClientSession`, if one is open."""
    global _http_session, _http_session_loop, _http_session_aiohttp
    session = _http_session
    _http_session = None
    _http_session_loop = None
    _http_session_aiohttp = None
    if session is None:
        return
    if getattr(session, "closed", False) is True:
        return
    close_fn = getattr(session, "close", None)
    if callable(close_fn):
        try:
            res = close_fn()
            if inspect.isawaitable(res):
                await res
        except Exception as exc:
            logger.debug("Error closing shared backend HTTP session: %s", exc)


class _InternalResponse(NamedTuple):
    """
    Result of an internal HTTP request to the backend.

    Attributes:
        status: HTTP status code returned by the server.
        data: Parsed JSON dictionary if response body was valid JSON, otherwise None.
        text: Raw response body string.
    """

    status: int
    data: Optional[Dict[str, Any]] = None
    text: str = ""


async def _post_internal(
    path: str,
    payload: Dict[str, Any],
    log_context: Optional[str] = None,
) -> Optional[_InternalResponse]:
    """
    Posts a JSON payload to the internal Laravel backend API.

    Handles environment resolution and validation (BACKEND_INTERNAL_URL,
    VOICE_INTERNAL_SECRET), aiohttp library availability check, header
    construction, URL joining with trailing-slash tolerance, session
    management with a 5-second total timeout, and response body / JSON parsing.

    Args:
        path: Relative or absolute route path (e.g. '/api/internal/sessions/1/fail').
        payload: Dict to serialize as JSON.
        log_context: Optional context description for validation warnings
            (e.g. 'failure' or 'turn metrics').

    Returns:
        _InternalResponse(status, data, text) if the HTTP request completed,
        or None if prerequisite checks failed (missing secret or missing aiohttp).

    Raises:
        Exception: Propagates transport/network errors (e.g. connection refused,
            client timeouts) so callers can apply their own retry or error policy.
    """
    backend_url = os.getenv("BACKEND_INTERNAL_URL", "http://host.docker.internal:8000")
    secret = os.getenv("VOICE_INTERNAL_SECRET", "")

    log_suffix = f" {log_context}" if log_context else ""
    if not secret:
        logger.warning("VOICE_INTERNAL_SECRET is unset; cannot report%s to backend", log_suffix)
        return None

    if aiohttp is None:
        logger.warning("aiohttp is not installed; cannot report%s to backend", log_suffix)
        return None

    clean_base = (backend_url or "http://host.docker.internal:8000").rstrip("/")
    clean_path = path if path.startswith("/") else f"/{path}"
    endpoint = f"{clean_base}{clean_path}"

    headers = {
        "X-Internal-Secret": secret,
        "Content-Type": "application/json",
        "Accept": "application/json",
    }

    session = _get_http_session()
    async with session.post(
        endpoint,
        json=payload,
        headers=headers,
        timeout=aiohttp.ClientTimeout(total=5),
        allow_redirects=False,
    ) as response:
        status = response.status
        text = ""
        data = None
        try:
            raw_text = await response.text()
            text = raw_text if isinstance(raw_text, str) else str(raw_text)
        except Exception:
            pass

        if hasattr(response, "json") and callable(response.json):
            try:
                raw_json = await response.json()
                if isinstance(raw_json, dict):
                    data = raw_json
            except Exception:
                pass

        if data is None and text:
            try:
                parsed = json.loads(text)
                if isinstance(parsed, dict):
                    data = parsed
            except Exception:
                pass

        return _InternalResponse(status=status, data=data, text=text)


async def report_session_failure(session_id: Optional[int], reason: str) -> None:
    """
    Reports fatal session errors to Laravel backend (POST /api/internal/sessions/{id}/fail).
    Guarded by VOICE_INTERNAL_SECRET.
    Allowed reasons: ['stt_failed', 'tts_failed', 'llm_failed', 'agent_error'].
    """
    if not session_id:
        return

    valid_reasons = {"stt_failed", "tts_failed", "llm_failed", "agent_error"}
    payload_reason = reason if reason in valid_reasons else "agent_error"
    path = f"/api/internal/sessions/{session_id}/fail"
    payload = {"reason": payload_reason}

    max_retries = 1
    for attempt in range(max_retries + 1):
        try:
            response = await _post_internal(path, payload, log_context="failure")
            if response is None:
                return

            status = response.status
            if 200 <= status < 300:
                logger.info(
                    "Failure reported to backend for session %s (reason: %s): HTTP %s",
                    session_id,
                    payload_reason,
                    status,
                )
                return
            elif status == 404:
                logger.info(
                    "Session %s already terminal on backend (HTTP 404)",
                    session_id,
                )
                return
            elif status >= 500:
                if attempt < max_retries:
                    logger.warning(
                        "Backend error reporting failure for session %s: HTTP %s; retrying...",
                        session_id,
                        status,
                    )
                    await asyncio.sleep(0.5)
                    continue
                logger.error(
                    "Backend error reporting failure for session %s: HTTP %s",
                    session_id,
                    status,
                )
                return
            else:
                logger.warning(
                    "Backend rejected failure report for session %s: HTTP %s",
                    session_id,
                    status,
                )
                return
        except Exception as exc:
            if attempt < max_retries:
                logger.warning(
                    "Retrying failure notification for session %s (attempt %d/%d): %s",
                    session_id,
                    attempt + 1,
                    max_retries + 1,
                    exc,
                )
                await asyncio.sleep(0.5)
                continue
            logger.error("Failed to notify backend about session %s failure: %s", session_id, exc)
            capture_exception(
                exc,
                tags={
                    "voice_session_id": str(session_id) if session_id is not None else "unknown",
                    "failure_path": "backend_report",
                },
            )


async def report_session_turn(session_id: Optional[int], payload: Dict[str, Any]) -> None:
    """
    Reports per-turn latency and transcript to Laravel backend (POST /api/internal/sessions/{id}/turns).
    Guarded by VOICE_INTERNAL_SECRET.
    Retries transient 5xx and network/timeout errors with short bounded backoff; does not retry 4xx.
    Never raises exceptions: failures are logged as warnings and do not interrupt conversation.
    """
    if not session_id:
        return

    path = f"/api/internal/sessions/{session_id}/turns"
    turn_id = payload.get("turn_id")

    for attempt in range(TURN_REPORT_MAX_RETRIES + 1):
        try:
            response = await _post_internal(path, payload, log_context="turn metrics")
            if response is None:
                return

            status = response.status
            if 200 <= status < 300:
                logger.info(
                    "Turn %s latency reported to backend for session %s: HTTP %s",
                    turn_id,
                    session_id,
                    status,
                )
                return

            if status >= 500:
                if attempt < TURN_REPORT_MAX_RETRIES:
                    delay = TURN_REPORT_RETRY_BASE_DELAY * (2 ** attempt)
                    logger.warning(
                        "Backend error reporting turn %s for session %s: HTTP %s; retrying in %.2fs...",
                        turn_id,
                        session_id,
                        status,
                        delay,
                    )
                    await asyncio.sleep(delay)
                    continue
                logger.warning(
                    "Backend rejected turn %s for session %s after %d attempts: HTTP %s: %s",
                    turn_id,
                    session_id,
                    attempt + 1,
                    status,
                    response.text,
                )
                return

            # 4xx or other non-5xx responses are deterministic rejections; do not retry.
            logger.warning(
                "Backend rejected turn %s for session %s: HTTP %s: %s",
                turn_id,
                session_id,
                status,
                response.text,
            )
            return
        except Exception as exc:
            if attempt < TURN_REPORT_MAX_RETRIES:
                delay = TURN_REPORT_RETRY_BASE_DELAY * (2 ** attempt)
                logger.warning(
                    "Retrying turn %s report for session %s (attempt %d/%d) after error: %s",
                    turn_id,
                    session_id,
                    attempt + 1,
                    TURN_REPORT_MAX_RETRIES + 1,
                    exc,
                )
                await asyncio.sleep(delay)
                continue
            logger.warning(
                "Failed to report turn %s for session %s to backend: %s",
                turn_id,
                session_id,
                exc,
            )


async def report_session_complete(
    session_id: Optional[int], payload: Dict[str, Any]
) -> bool:
    """
    Reports session completion and optional transcript/metrics to Laravel backend
    (POST /api/internal/sessions/{id}/complete).
    Guarded by VOICE_INTERNAL_SECRET.
    Retries transient 5xx and network/timeout errors with short bounded backoff;
    does not retry 4xx. Never raises exceptions.
    """
    if not session_id:
        return False

    path = f"/api/internal/sessions/{session_id}/complete"

    for attempt in range(TURN_REPORT_MAX_RETRIES + 1):
        try:
            response = await _post_internal(path, payload, log_context="completion")
            if response is None:
                return False

            status = response.status
            if 200 <= status < 300:
                logger.info(
                    "Session completion reported to backend for session %s: HTTP %s",
                    session_id,
                    status,
                )
                return True

            if status >= 500:
                if attempt < TURN_REPORT_MAX_RETRIES:
                    delay = TURN_REPORT_RETRY_BASE_DELAY * (2 ** attempt)
                    logger.warning(
                        "Backend error reporting completion for session %s: HTTP %s; retrying in %.2fs...",
                        session_id,
                        status,
                        delay,
                    )
                    await asyncio.sleep(delay)
                    continue
                logger.warning(
                    "Backend rejected completion for session %s after %d attempts: HTTP %s: %s",
                    session_id,
                    attempt + 1,
                    status,
                    response.text,
                )
                return False

            logger.warning(
                "Backend rejected completion for session %s: HTTP %s: %s",
                session_id,
                status,
                response.text,
            )
            return False
        except Exception as exc:
            if attempt < TURN_REPORT_MAX_RETRIES:
                delay = TURN_REPORT_RETRY_BASE_DELAY * (2 ** attempt)
                logger.warning(
                    "Retrying completion report for session %s (attempt %d/%d) after error: %s",
                    session_id,
                    attempt + 1,
                    TURN_REPORT_MAX_RETRIES + 1,
                    exc,
                )
                await asyncio.sleep(delay)
                continue
            logger.warning(
                "Failed to report completion for session %s to backend: %s",
                session_id,
                exc,
            )
            return False

    return False


__all__ = [
    "TURN_REPORT_MAX_RETRIES",
    "TURN_REPORT_RETRY_BASE_DELAY",
    "_InternalResponse",
    "_post_internal",
    "close_http_session",
    "report_session_complete",
    "report_session_failure",
    "report_session_turn",
]
