# Menimpa Vision

Layanan FastAPI lokal (default `127.0.0.1:8100`) yang menjalankan model ONNX untuk Menimpa. Hanya dipanggil
oleh Laravel, dengan header `X-Vision-Token`. Lihat `docs/ARSITEKTUR.md` §6.3.

## Pasang

```powershell
cd vision
Copy-Item .env.example .env   # isi VISION_TOKEN = nilai yang sama dengan .env Laravel
uv sync --extra cpu           # atau: uv sync --extra directml  (GPU, Windows)
```

Di Linux/WSL, `skia-python` (render teks) butuh pustaka sistem: `sudo apt-get install libegl1 libgl1`.
Di Windows tidak perlu apa-apa.

## Jalankan

```powershell
uv run python -m menimpa_vision
```

Cek: <http://127.0.0.1:8100/health>.

## Kualitas

```powershell
uv run ruff check .
uv run ruff format --check .
uv run pyright
uv run pytest -m "not models"
uv run pip-audit
```

Test bertanda `models` butuh berkas model asli di `models/` dan tidak dijalankan di CI.
