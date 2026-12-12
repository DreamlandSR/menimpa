"""Konfigurasi layanan vision dari variabel lingkungan / berkas `vision/.env`."""

from __future__ import annotations

from enum import StrEnum
from pathlib import Path

from pydantic import Field, SecretStr, model_validator
from pydantic_settings import BaseSettings, SettingsConfigDict

LOOPBACK_HOSTS = frozenset({"127.0.0.1", "localhost", "::1"})


class Provider(StrEnum):
    CPU = "cpu"
    DIRECTML = "directml"


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_prefix="VISION_",
        env_file=".env",
        env_file_encoding="utf-8",
        extra="ignore",
    )

    host: str = "127.0.0.1"
    port: int = Field(default=8100, ge=1, le=65535)
    token: SecretStr = SecretStr("")
    provider: Provider = Provider.CPU
    threads: int = Field(default=0, ge=0)
    max_concurrency: int = Field(default=2, ge=1)
    models_dir: Path = Path("./models")
    fonts_dir: Path = Field(default=Path("../fonts"), validation_alias="MENIMPA_FONTS_DIR")
    allow_lan: bool = False

    @model_validator(mode="after")
    def _only_loopback_unless_allowed(self) -> Settings:
        if self.host not in LOOPBACK_HOSTS and not self.allow_lan:
            raise ValueError(
                f"VISION_HOST={self.host} bukan alamat loopback. "
                "Set VISION_ALLOW_LAN=true bila memang sengaja (mode LAN)."
            )
        return self

    @property
    def token_configured(self) -> bool:
        return bool(self.token.get_secret_value())
