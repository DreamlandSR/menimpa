"""Pembatas permintaan berat paralel (VISION_MAX_CONCURRENCY), agar RAM tidak meledak (ARSITEKTUR §6.3)."""

from __future__ import annotations

import threading
from collections.abc import Iterator
from contextlib import contextmanager


class BusyError(Exception):
    """Semua slot terpakai lebih lama dari batas tunggu → 503 `busy`; Laravel mencoba ulang."""


class HeavyLimiter:
    def __init__(self, slots: int, wait_seconds: float = 5.0) -> None:
        self._semaphore = threading.BoundedSemaphore(max(1, slots))
        self._wait = wait_seconds

    @contextmanager
    def slot(self) -> Iterator[None]:
        if not self._semaphore.acquire(timeout=self._wait):
            raise BusyError
        try:
            yield
        finally:
            self._semaphore.release()
