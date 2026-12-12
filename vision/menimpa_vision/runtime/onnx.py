"""Pembuatan InferenceSession ONNX Runtime dengan pengaturan layanan (provider, jumlah thread)."""

from __future__ import annotations

from pathlib import Path
from typing import Any

from menimpa_vision.config import Provider, Settings
from menimpa_vision.runtime.manifest import ManifestError, load_manifest
from menimpa_vision.runtime.sessions import resolve_providers


class ModelUnavailableError(Exception):
    """Berkas model belum diunduh atau manifest tidak memuatnya (Laravel: `vision_model_missing`)."""


def model_path(settings: Settings, name: str) -> Path:
    """Path berkas model `name` dari models.toml; gagal bila tidak terdaftar atau belum diunduh."""
    try:
        entries = load_manifest(settings.models_dir)
    except (ManifestError, OSError) as e:
        raise ModelUnavailableError("models.toml tidak bisa dibaca") from e
    for entry in entries:
        if entry.name == name:
            path = entry.path(settings.models_dir)
            if not path.is_file():
                raise ModelUnavailableError(f"Model '{name}' belum diunduh")
            return path
    raise ModelUnavailableError(f"Model '{name}' tidak ada di manifest")


def create_session(path: Path, settings: Settings) -> Any:
    """Sesi dengan optimasi graf penuh; DirectML butuh mem_pattern mati (dokumentasi ORT)."""
    import onnxruntime as ort  # impor malas: layanan tetap bisa jalan (health) tanpa onnxruntime

    opts = ort.SessionOptions()
    opts.graph_optimization_level = ort.GraphOptimizationLevel.ORT_ENABLE_ALL
    opts.intra_op_num_threads = settings.threads
    opts.inter_op_num_threads = 1
    opts.execution_mode = ort.ExecutionMode.ORT_SEQUENTIAL
    opts.log_severity_level = 3
    if settings.provider is Provider.DIRECTML:
        opts.enable_mem_pattern = False
    return ort.InferenceSession(str(path), sess_options=opts, providers=resolve_providers(settings.provider))
