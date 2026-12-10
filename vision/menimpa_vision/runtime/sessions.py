"""Pemuatan model ONNX secara malas (lazy) dan pemilihan execution provider.

Model baru dimuat saat pertama kali dibutuhkan, lalu disimpan di registri agar permintaan
berikutnya tidak memuat ulang. Belum ada model terdaftar di T-02; loader didaftarkan di tugas berikutnya.
"""

from __future__ import annotations

import logging
import threading
from collections.abc import Callable
from typing import Any

from menimpa_vision.config import Provider

logger = logging.getLogger(__name__)

ORT_PROVIDER_NAMES: dict[Provider, str] = {
    Provider.CPU: "CPUExecutionProvider",
    Provider.DIRECTML: "DmlExecutionProvider",
}


def available_providers() -> list[str]:
    """Daftar execution provider ONNX Runtime yang terpasang; kosong bila onnxruntime tidak ada."""
    try:
        import onnxruntime as ort  # impor opsional: belum tentu terpasang
    except ImportError:
        return []
    return list(ort.get_available_providers())


def resolve_providers(preferred: Provider, available: list[str] | None = None) -> list[str]:
    """Urutan provider untuk InferenceSession; selalu diakhiri CPU sebagai cadangan."""
    available = available_providers() if available is None else available
    cpu = ORT_PROVIDER_NAMES[Provider.CPU]
    wanted = ORT_PROVIDER_NAMES[preferred]
    if preferred is not Provider.CPU and wanted not in available:
        logger.warning("Provider %s tidak tersedia; memakai CPU.", wanted)
    order = [wanted, cpu] if wanted != cpu else [cpu]
    return [p for p in order if p in available] or [cpu]


Loader = Callable[[], Any]


class ModelRegistry:
    """Registri model dengan pemuatan malas yang aman terhadap akses bersamaan."""

    def __init__(self) -> None:
        self._loaders: dict[str, Loader] = {}
        self._loaded: dict[str, Any] = {}
        self._lock = threading.Lock()

    def register(self, name: str, loader: Loader) -> None:
        if name in self._loaders:
            raise ValueError(f"Model '{name}' sudah terdaftar.")
        self._loaders[name] = loader

    def get(self, name: str) -> Any:
        if name in self._loaded:
            return self._loaded[name]
        with self._lock:
            if name not in self._loaded:
                try:
                    loader = self._loaders[name]
                except KeyError:
                    raise KeyError(f"Model '{name}' tidak terdaftar.") from None
                self._loaded[name] = loader()
            return self._loaded[name]

    def unload(self, name: str) -> None:
        with self._lock:
            self._loaded.pop(name, None)

    @property
    def registered(self) -> list[str]:
        return sorted(self._loaders)

    @property
    def loaded(self) -> list[str]:
        return sorted(self._loaded)
