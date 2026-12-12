from __future__ import annotations

import pytest
from pydantic import ValidationError

from menimpa_vision.config import Provider
from tests.conftest import make_settings


def test_default_bind_loopback_port_8100() -> None:
    s = make_settings()

    assert s.host == "127.0.0.1"
    assert s.port == 8100
    assert s.provider is Provider.CPU
    assert s.max_concurrency == 2


def test_host_non_loopback_ditolak_tanpa_izin_lan() -> None:
    with pytest.raises(ValidationError, match="VISION_ALLOW_LAN"):
        make_settings(host="0.0.0.0")  # noqa: S104 - memang menguji penolakan


def test_host_non_loopback_diizinkan_dengan_mode_lan() -> None:
    s = make_settings(host="0.0.0.0", allow_lan=True)  # noqa: S104

    assert s.host == "0.0.0.0"  # noqa: S104


def test_token_tidak_tampil_di_repr() -> None:
    s = make_settings(token="rahasia-sekali")

    assert "rahasia-sekali" not in repr(s)
    assert "rahasia-sekali" not in str(s.model_dump())


def test_membaca_variabel_lingkungan(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("VISION_PORT", "8200")
    monkeypatch.setenv("VISION_PROVIDER", "directml")
    monkeypatch.setenv("MENIMPA_FONTS_DIR", "C:/fonts")

    s = make_settings()

    assert s.port == 8200
    assert s.provider is Provider.DIRECTML
    assert s.fonts_dir.as_posix() == "C:/fonts"
