from __future__ import annotations

import threading

import pytest

from menimpa_vision.config import Provider
from menimpa_vision.runtime.sessions import ModelRegistry, resolve_providers

CPU = "CPUExecutionProvider"
DML = "DmlExecutionProvider"


def test_cpu_hanya_cpu() -> None:
    assert resolve_providers(Provider.CPU, [CPU]) == [CPU]


def test_directml_tersedia_diutamakan_dengan_cadangan_cpu() -> None:
    assert resolve_providers(Provider.DIRECTML, [DML, CPU]) == [DML, CPU]


def test_directml_tidak_tersedia_kembali_ke_cpu() -> None:
    assert resolve_providers(Provider.DIRECTML, [CPU]) == [CPU]


def test_registri_memuat_malas_dan_sekali_saja() -> None:
    calls: list[int] = []
    reg = ModelRegistry()
    reg.register("dummy", lambda: calls.append(1) or object())

    assert reg.loaded == []
    first = reg.get("dummy")
    second = reg.get("dummy")

    assert first is second
    assert calls == [1]
    assert reg.loaded == ["dummy"]


def test_registri_aman_untuk_akses_bersamaan() -> None:
    calls: list[int] = []
    gate = threading.Event()

    def loader() -> object:
        gate.wait(1)
        calls.append(1)
        return object()

    reg = ModelRegistry()
    reg.register("lambat", loader)
    threads = [threading.Thread(target=reg.get, args=("lambat",)) for _ in range(8)]
    for t in threads:
        t.start()
    gate.set()
    for t in threads:
        t.join()

    assert calls == [1]


def test_model_tak_terdaftar_error_jelas() -> None:
    with pytest.raises(KeyError, match="tidak terdaftar"):
        ModelRegistry().get("tidak-ada")


def test_daftar_ganda_ditolak() -> None:
    reg = ModelRegistry()
    reg.register("a", object)
    with pytest.raises(ValueError, match="sudah terdaftar"):
        reg.register("a", object)


def test_unload_mengosongkan_model() -> None:
    reg = ModelRegistry()
    reg.register("a", object)
    reg.get("a")
    reg.unload("a")

    assert reg.loaded == []
