"""
Process-wide logging for the voice agent worker.

One logger for the whole worker, so a session's log lines land under the same
name and through the same handler whichever module emits them.
"""

import logging

logger = logging.getLogger("ai-language-coach-agent")
logger.setLevel(logging.INFO)
# The worker owns its stdout format: CloudWatch parses the TURN_LATENCY lines
# emitted beside them. Propagating to the root logger as well would print every
# line twice as soon as anything else configures logging.
logger.propagate = False
if not logger.handlers:
    _log_handler = logging.StreamHandler()
    _log_handler.setFormatter(
        logging.Formatter("%(asctime)s [%(levelname)s] %(name)s: %(message)s")
    )
    logger.addHandler(_log_handler)

__all__ = [
    "logger",
]
