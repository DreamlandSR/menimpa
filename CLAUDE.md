# Aturan Proyek: Menimpa
Mewarisi aturan global perusahaan. Aturan di bawah bersifat tambahan.

## Stack
- Framework: Laravel 13 + Inertia + Vue 3 (TypeScript) + Konva.js · Bahasa: PHP ≥ 8.3, TS, Python 3.12
- DB/ORM: MySQL (Laragon) + Eloquent · Antrean: driver `database` + `queue:work`
- Styling/UI: Tailwind CSS 4, Reka UI · Test: Pest, Vitest, Playwright, pytest
- Vision: FastAPI di 127.0.0.1:8100, ONNX Runtime (CPU, opsional DirectML), dikelola `uv`

## Perintah (Windows PowerShell — jangan pakai `&&`, pakai `;` atau baris terpisah)
- Dev: `./scripts/dev.ps1` · Model: `./scripts/download-models.ps1` · Vision: `uv sync --directory vision --extra cpu` lalu `uv run --directory vision python -m menimpa_vision`
- Lint: `vendor/bin/pint --test` ; `npm run lint` ; `uv run --directory vision ruff check .` ; `Invoke-ScriptAnalyzer -Path scripts -Recurse -Settings scripts/PSScriptAnalyzerSettings.psd1`
- Type-check: `vendor/bin/phpstan analyse` ; `npx vue-tsc --noEmit` ; `uv run --directory vision pyright`
- Test: `php artisan test` ; `npm run test` ; `uv run --directory vision pytest -m "not models"` ; `Invoke-Pester scripts/tests` ; `npx playwright test`
- Build: `npm run build` · Bersihkan berkas lama: `php artisan menimpa:prune --dry-run`

## Struktur & konvensi
- Laravel = pemilik data & orkestrasi; vision = fungsi murni tanpa DB/berkas permanen.
- Gambar asli tidak pernah ditimpa; editan = dokumen JSON (`project_revisions`) + aset raster imutabel.
- Operasi > 3 dtk lewat job + `processing_runs`; browser mem-polling `GET /api/v1/runs/{id}`.
- Semua akses proyek lewat `ProjectPolicy`; input lewat Form Request; ID proyek/asset = ULID.
- Teks UI berbahasa Indonesia, dipusatkan agar siap i18n.
- Skrip `.ps1/.psm1` hanya ASCII dan harus jalan di Windows PowerShell 5.1; dependensi PHP dikunci ke platform 8.3.
- Setiap aksi seret di kanvas wajib punya padanan input angka (WCAG 2.5.7); cek tata letak 360 px.
- Catat waktu per tahap di `processing_runs.timings`; target deteksi + hapus 1080p < 5 dtk.

## Larangan khusus proyek
- Jangan memakai Horizon/Redis/Reverb, Rust, atau API berbayar untuk fungsi inti.
- AI opsional hanya lewat 9router lokal (bukan OpenRouter/API cloud langsung), dipanggil hanya dari Laravel;
  aplikasi harus lengkap dengan `NINEROUTER_ENABLED=false` atau 9router mati. Edit gambar wajib dialog konfirmasi.
- Jangan pernah melewatkan metadata ekspor; jangan mematikan label tanpa endpoint konfirmasi.
- Jangan commit `vision/models/*` (kecuali `models.toml`), berkas `storage/`, `.env`, atau gambar uji
  yang lisensinya tidak jelas.
- Jangan menambah font tanpa lisensi OFL/Apache/UFL dan entri di `fonts/manifest.json` + `LICENSES.md`.
- Jangan menyimpan isi gambar, teks OCR lengkap, prompt, atau API key di log.
- Jangan mengikat Laravel/vision ke `0.0.0.0` kecuali `MENIMPA_ALLOW_LAN=true`.
- Jangan menghentikan proses yang bukan dimulai oleh skrip/tugas sendiri.

## Dokumen acuan
- docs/PRD.md, docs/ARSITEKTUR.md, docs/TASKS.md, docs/qa/
