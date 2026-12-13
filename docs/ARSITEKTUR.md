# Arsitektur: Menimpa
Versi: 0.3 · Tanggal: 11 Desember 2026 · Acuan: `docs/PRD.md` v0.3 (v0.1 disetujui Gerbang 2, 10 Des 2026)

> Status: **v0.3 disetujui (11 Des 2026).** v0.1 lolos Gerbang 2 pada 10 Des 2026; lihat [Riwayat perubahan](#riwayat-perubahan).
> Versi pustaka yang tertulis "terbaru" dikunci di lockfile (`composer.lock`, `package-lock.json`,
> `uv.lock`) pada tugas setup T-01, lalu dicatat di README.

---

## 1. Gambaran umum

```
 Browser (Vue 3 + Inertia + Konva)
   │  HTTP (sesi + CSRF), polling status job
   ▼
 Laravel 13  ─────────────► MySQL (Laragon): proyek, area teks, revisi, run, font, pengaturan, jobs
   │  │  queue: driver database, `php artisan queue:work`
   │  └──► storage/app/private/projects/<ulid>/…   (berkas sesi)
   │
   ├──► Layanan vision (FastAPI, 127.0.0.1:8100, token rahasia)
   │      RapidOCR · OpenCV · LaMa · MobileSAM · pencocokan font · render teks · ekspor+metadata
   │      ONNX Runtime CPU (opsional DirectML)
   │
   └──► 9router (opsional, dinyalakan pengguna, 127.0.0.1:20128/v1, hanya dari Laravel, NINEROUTER_ENABLED)
          └──► penyedia AI yang tersambung via OAuth/langganan di dasbor 9router
```

Prinsip:
1. **Laravel = pemilik data dan orkestrasi.** Ia menyimpan berkas & status, memvalidasi input, memanggil
   vision/9router, dan menjadi satu-satunya pintu dari browser.
2. **Vision = fungsi murni per permintaan.** Menerima gambar/parameter, mengembalikan hasil. Tidak menulis
   ke DB, tidak menyimpan berkas di luar durasi permintaan. Cache di memori (embedding SAM, model) hanya
   optimasi; kebenaran hasil tidak bergantung pada cache.
3. **Editan = dokumen non-destruktif.** Gambar asli tidak pernah ditimpa. Hasil raster (patch inpaint)
   disimpan sebagai berkas imutabel; dokumen editor (JSON) merujuk berkas-berkas itu. Undo/redo cukup
   berpindah ke versi dokumen sebelumnya.
4. **Tanpa 9router tetap lengkap.** Semua fitur MVP punya jalur lokal; 9router hanya menambah
   (urutan font, ide teks, varian perbaikan). 9router mati = fitur AI disembunyikan, bukan error.

## 2. Stack & versi

| Lapisan | Pilihan | Alasan |
|---|---|---|
| Runtime web | PHP ≥ 8.3 (dari Laragon), Laravel 13 | Ditetapkan. Laravel 13 butuh PHP 8.3+ |
| Frontend | Inertia (adapter Laravel + Vue, versi stabil terbaru), Vue 3.5+, **TypeScript**, Vite | Ditetapkan; TS untuk keamanan tipe dokumen editor |
| Kanvas | Konva.js + vue-konva | Ditetapkan; layer, transformer, hit-test, event sentuh |
| State | Pinia | Store dokumen editor + tumpukan undo |
| UI/Styling | Tailwind CSS 4, komponen sendiri; Reka UI (headless, aksesibel) untuk dialog/slider/popover | Dialog & slider aksesibel tanpa menulis ARIA dari nol |
| DB | MySQL 8 (Laragon), Eloquent | Ditetapkan |
| Antrean | driver `database`, `queue:work` | Ditetapkan; tanpa Redis/Horizon |
| Scheduler | `php artisan schedule:work` (dijalankan oleh `dev.ps1`) | Pembersihan otomatis tanpa Task Scheduler Windows |
| Vision | Python 3.12 (uv), FastAPI + Uvicorn, Pydantic v2 | Ditetapkan |
| Inferensi | `onnxruntime` (CPU) **atau** `onnxruntime-directml` — extra uv yang saling eksklusif | Dua paket tidak boleh terpasang bersamaan |
| OCR | `rapidocr` + `onnxruntime` (model PP-OCR det + rec Latin/Inggris, ONNX) | Ditetapkan |
| Citra | `opencv-python-headless`, `numpy`, `Pillow` | Masker, inpaint cepat, I/O, metadata PNG |
| Render teks | **`uharfbuzz`** (shaping: kerning, ligatur, diakritik) + **`skia-python`** (gambar path glyph: isi, stroke dengan join bulat, bayangan, anti-alias) + OpenCV (warp perspektif) | Pillow tanpa libraqm tidak melakukan kerning; skia memberi stroke & AA yang rapi. *Spike* di T-10; fallback: Pillow `stroke_width` |
| Metadata | Penulis XMP sendiri (string XML) + `piexif` untuk EXIF JPG + Pillow `PngInfo` (iTXt) | Tanpa dependensi biner (exiftool hanya untuk test) |
| Model inpaint | LaMa (big-lama) ONNX, input tetap 512×512 | Ditetapkan |
| Segmentasi | MobileSAM ONNX (encoder + decoder terpisah) | Ditetapkan; encoder sekali per gambar |
| Test | Pest (PHP), Vitest + Vue Test Utils, Playwright (E2E), pytest | |
| Kualitas kode | Pint, Larastan (PHPStan lvl 6+), ESLint + Prettier, `vue-tsc`, Ruff (lint+format), Pyright, PSScriptAnalyzer | |

**Tidak dipakai:** Redis, Horizon, Reverb/WebSocket (diganti polling), Rust, OpenRouter, panggilan langsung ke
API AI cloud (semua lewat 9router lokal milik pengguna).

Lisensi model (**wajib diverifikasi ulang di T-05 dari sumber resmi** sebelum dicatat final di
`vision/models/README.md`): LaMa — Apache-2.0; MobileSAM — Apache-2.0; PaddleOCR & RapidOCR — Apache-2.0.
Berkas ONNX hasil konversi pihak ketiga juga dicatat sumber & lisensinya.

## 3. Struktur folder

```
menimpa/
├─ app/
│  ├─ Actions/                 # satu kelas per aksi domain (CreateProjectFromUpload, StartErase, …)
│  ├─ Console/Commands/        # menimpa:prune, menimpa:fonts-sync, menimpa:qa-run
│  ├─ Domain/Document/         # DTO & validator dokumen editor (versi skema)
│  ├─ Http/
│  │  ├─ Controllers/          # Page* (Inertia) & Api\* (JSON)
│  │  ├─ Middleware/           # EnsureTermsAccepted, EnsureNineRouterAvailable
│  │  ├─ Requests/             # Form Request per endpoint
│  │  └─ Resources/            # API Resource (bentuk JSON keluar)
│  ├─ Jobs/                    # DetectTextJob, EraseRegionsJob, MatchFontsJob, ExportJob, AiFixJob, …
│  ├─ Models/
│  ├─ Policies/                # ProjectPolicy (single-user: izinkan; titik tunggal bila kelak ada akun)
│  └─ Services/
│     ├─ Vision/VisionClient.php        # HTTP client + token + timeout + mapping error
│     ├─ NineRouter/NineRouterClient.php, NineRouterStatus.php, UsageGuard.php
│     ├─ Storage/ProjectStorage.php     # path, tulis/baca berkas proyek
│     └─ Retention/Pruner.php
├─ bootstrap/ config/ (config/menimpa.php, config/services.php)
├─ database/ (migrations, factories, seeders)
├─ fonts/                       # DIBUNDEL & di-commit (±200 font, ±40–60 MB)
│  ├─ files/<family>/*.ttf|otf
│  ├─ licenses/<family>/OFL.txt|LICENSE.txt|UFL.txt
│  ├─ sources.json              # daftar keluarga + commit google/fonts terpatok (masukan build_fonts)
│  ├─ manifest.json             # id, family, style, weight, kategori, berkas, sha256, lisensi, sumber, alias padanan
│  └─ LICENSES.md               # tabel lisensi (dihasilkan dari manifest, dicek CI)
├─ resources/js/
│  ├─ pages/                    # Home.vue, Editor.vue, Terms.vue, Settings.vue, Status.vue
│  ├─ components/editor/        # CanvasStage, LayerText, LayerMask, BrushTool, CompareSlider, panel-panel
│  ├─ components/ui/            # tombol, dialog, slider aksesibel
│  ├─ stores/                   # editorDocument.ts (Pinia), history.ts, runs.ts
│  ├─ lib/                      # api.ts, polling.ts, fit-text.ts, color.ts, geometry.ts
│  └─ types/document.ts         # tipe dokumen editor (cermin app/Domain/Document)
├─ routes/web.php               # halaman Inertia + /api/v1/* (middleware web: sesi + CSRF)
├─ routes/console.php           # jadwal: prune tiap jam
├─ storage/app/private/projects/<ulid>/…   # berkas sesi (di-.gitignore)
├─ tests/ (Feature, Unit)  ·  tests-e2e/ (Playwright)  ·  resources/js/**/*.spec.ts (Vitest)
├─ vision/
│  ├─ pyproject.toml, uv.lock
│  ├─ menimpa_vision/
│  │  ├─ main.py (FastAPI app, auth token, /health)
│  │  ├─ api/ (detect.py, mask.py, inpaint.py, fonts.py, style.py, render.py, segment.py, export.py)
│  │  ├─ core/ (ocr.py, text_mask.py, inpaint.py, sam.py, font_match.py,
│  │  │         style_estimate.py, texture.py, text_render.py, label.py, metadata.py, imageio.py)
│  │  └─ runtime/ (sessions.py: pemuatan model malas + provider ONNX, timing.py)
│  ├─ models/                   # TIDAK di-commit; diisi scripts/download-models
│  │  └─ models.toml            # DI-commit: nama, URL, sha256, ukuran, lisensi, sumber
│  ├─ tests/ (unit, fixtures sintetis kecil)
│  └─ qa/ (make_qa_set.py → qa-set/, run_benchmark.py → docs/qa/<versi>.md)
├─ qa-set/                      # manifest.json + README; gambar sintetis berkunci dibuat ulang, foto lokal tidak di-commit
│  └─ manifest.json             # berkas, kategori, sumber, lisensi
├─ scripts/
│  ├─ dev.ps1                   # nyalakan semua layanan + cek port
│  ├─ download-models.ps1       # pembungkus `uv run python -m menimpa_vision.tools.download_models`
│  └─ setup.ps1                 # instal dependensi pertama kali
├─ docs/ (PRD.md, ARSITEKTUR.md, TASKS.md, qa/)
├─ .github/workflows/ci.yml
├─ .env.example · CLAUDE.md · README.md
```

Font dibaca oleh dua pihak: vision (dari `../fonts` lewat `MENIMPA_FONTS_DIR`) dan browser (Laravel
menyajikan `/api/v1/fonts/{id}/file?v=<sha256[:12]>` dengan cache panjang, untuk pratinjau Konva via
`FontFace`). Pustaka dibangun ulang oleh `uv run --directory vision python -m menimpa_vision.tools.build_fonts`
(unduh dari commit terpatok, tulis berkas, lisensi, manifest, `LICENSES.md`; `--check` memvalidasi tanpa
jaringan); validasinya ada di `core/font_library.py` dan diuji pytest di CI.

## 4. Alur utama

### 4.1 Unggah → deteksi → hapus (jalur kritis K1 < 5 dtk, K1b < 12 dtk)
1. `POST /api/v1/projects` (multipart atau blob dari clipboard). Laravel memvalidasi (mime dari isi,
   ≤ 10 MB, ≤ 4096 px sisi terpanjang & ≤ 16 MP, WebP animasi ditolak), mendekode ulang via vision
   `/v1/image/normalize` (terapkan orientasi EXIF, buang semua metadata, konversi ke sRGB) → simpan
   `original.png`. Respons: id proyek → redirect ke editor.
2. Editor memanggil `POST /api/v1/projects/{p}/runs` `{type:"detect"}` → `DetectTextJob` →
   vision `/v1/detect`. OCR: det pada sisi terpanjang ≤ 960 px, rec per baris; hasil poligon 4 titik per
   baris + per kata (dari posisi karakter rec) + teks + skor.
3. Pengguna memilih area → `runs {type:"erase", region_ids}` → `EraseRegionsJob`:
   - vision `/v1/mask/text`: per area, potong dengan margin; klasterisasi warna (k-means di Lab, k=2..4)
     → klaster isi huruf (paling cocok dengan bentuk glyph dari OCR), klaster cincin di sekeliling isi
     = outline; deteksi bayangan dengan mencari salinan bergeser (korelasi masker isi terhadap piksel
     gelap/terang di sekitarnya); gabungan + dilasi kecil → masker biner per area. Bila keyakinan
     rendah (huruf < ±10 px atau klaster tidak tegas) → fallback "kotak + warna dominan" dan tandai
     `low_confidence`.
   - vision `/v1/inpaint` `{method:"cv_ns"}` (metode **Otomatis**, tahap 1): OpenCV Navier-Stokes/Telea pada
     potongan konteks (masker + margin), **komposit hanya di dalam masker** (feather 1–2 px). ±0,3 dtk per area.
   - Laravel menyimpan masker & patch cepat sebagai berkas, mencatat revisi dokumen baru, run `erase` selesai
     → **K1 berhenti di sini**. Lalu men-dispatch `RefineInpaintJob` (run `refine`, antrean `refine`).
   - Tahap 2 `RefineInpaintJob`: vision `/v1/inpaint` `{method:"lama"}` dengan masker yang sama. Strategi
     potongan (T-16, bukti di `docs/spikes/T-16.md`): konteks **persegi** di sekitar pita, diperkecil seragam ke
     512 (tanpa distorsi); potongan yang hampir sama (gabungan ≤ 1,3× yang terbesar) digabung → pita atas & bawah
     meme = **1** panggilan LaMa. Piksel bermasker dikosongkan sebelum LaMa, lalu warna tepi diselaraskan
     (selisih di cincin luar masker disebarkan halus ke dalam). Saat selesai, patch LaMa menggantikan patch cepat
     **hanya bila** semua patch cepat run itu masih ada di revisi aktif dan tidak tertimpa patch lain sesudahnya
     (diperiksa sebelum LaMa dan lagi di dalam transaksi); jika sudah berubah, hasil dibuang dan run ditandai
     `superseded`. Penggantian = revisi baru `refine` (undo kembali ke hasil cepat) → **K1b**.
   - Metode **Cepat saja** dan **Warna rata** tidak memicu tahap 2.
4. Browser mem-polling `GET /api/v1/runs/{run}` tiap 400 ms (backoff ke 1 dtk) hingga `done`, lalu
   memuat patch ke layer kanvas; run `refine` dipolling dengan interval 1 dtk dan area menampilkan indikator
   "sedang dihaluskan…". Pengguna tetap bisa mengedit selama tahap 2 berjalan.

Anggaran waktu (mesin acuan i7-1065G7, 2 area teks khas meme atas/bawah; terukur di spike T-05 →
`docs/spikes/T-05.md`):

| Tahap | Anggaran | Terukur T-05 (median) |
|---|---:|---:|
| normalisasi | 0,2 | 0,15 |
| OCR det + rec | 1,2 | 0,28 |
| masker | 0,5 | 0,04 (spike T-05); masker per huruf T-15: 0,27–0,35 (2 baris 1600×900), ±1 dtk saat CPU sibuk/baterai |
| inpaint cepat OpenCV, 2 area | 0,8 | ±0,6; T-16: 0,51 (seluruh run `erase` di server 1,38) |
| overhead antrean ×2 + HTTP | 1,5 | – |
| **K1: hasil pertama** | **≈ 4,2** | |
| LaMa 2 × 512 (tahap 2) | 8,0 | 8,1; T-16: potongan digabung → 1 × 512, 3,8 (run `refine` 4,07) |
| **K1b: hasil LaMa** | **< 12** | T-16 end-to-end: K1 median 4,10, K1b median 9,10 |

Pengaturan ONNX yang ditetapkan T-05: `intra_op_num_threads = jumlah core fisik` (bawaan ORT 2× lebih lambat),
`inter_op_num_threads = 1`, `ORT_ENABLE_ALL`, eksekusi sekuensial; LaMa **tidak** di-batch (tidak lebih cepat,
RAM +0,4 GB). DirectML tidak dipakai untuk LaMa (gagal di blok FFC pada Intel Iris); boleh untuk OCR/SAM.
Penghemat tambahan: `detect` dan `mask` dalam satu permintaan (`/v1/pipeline/detect-and-mask`) untuk
"Hapus semua teks". Worker: `queue:work --queue=default --sleep=1` untuk run interaktif **dan** worker kedua
`queue:work --queue=refine` agar LaMa tidak menahan antrean utama; `VISION_MAX_CONCURRENCY` ≥ 2. Waktu per
tahap dicatat di `processing_runs.timings`.

### 4.2 Gaya & render teks
1. `runs {type:"style", params:{region_ids}}` (tombol "Timpa teks" pada area terpilih; T-20) → vision `/v1/style/estimate` (warna isi/outline,
   tebal outline, bayangan, tinggi huruf, rotasi, 4 titik perspektif, perataan dari posisi baris,
   kapitalisasi) dan `/v1/fonts/match`:
   - **Prafilter** dengan indeks fitur per font yang dihitung sekali (`menimpa:fonts-sync` → vision
     `/v1/fonts/index`): rasio x-height/cap-height, rasio tebal goresan, lebar rata-rata per karakter,
     ada/tidaknya serif → 30 kandidat.
   - **Render-dan-bandingkan**: render teks OCR dengan tiap kandidat, luruskan (dewarp) masker isi asli,
     cocokkan skala, skor = IoU + jarak chamfer pada tepi. Top-5 + skor + `low_confidence`.
   - Bila 9router aktif & diizinkan: Laravel mengirim potongan area + gambar pratinjau top-5 ke model
     vision untuk diurutkan ulang (US-19); urutan lokal tetap disimpan.
2. Pratinjau interaktif di **browser** (Konva Text + font dari `/fonts/{id}`, stroke & bayangan Konva,
   transform perspektif sederhana) — tujuannya responsif (< 200 ms), bukan identik.
3. Hasil akurat dirender di **vision** `/v1/render/text` (uharfbuzz + skia, warp perspektif, penyamaan
   tekstur) saat pengguna berhenti mengubah (debounce 600 ms) dan saat ekspor; hasil menggantikan
   pratinjau di kanvas. Auto-fit dihitung di vision (pencarian biner ukuran + pematahan baris) dan
   logika yang sama dicerminkan di `lib/fit-text.ts` untuk pratinjau.
4. Penyamaan tekstur (`core/texture.py`): estimasi sigma noise (MAD pada residu high-pass di sekitar
   area), blur (varians Laplacian dibanding tepi teks asli), kualitas JPEG (estimasi dari tabel kuantisasi
   bila gambar asli JPEG, jika tidak dari energi blok 8×8). Diterapkan ke lapisan teks: blur Gaussian →
   noise Gaussian sesuai sigma → siklus encode/decode JPEG pada kualitas terestimasi, dengan slider kekuatan.

### 4.3 Ganti visual
1. `POST /api/v1/projects/{p}/segment/embed` (sinkron, ≤ 3 dtk) → vision `/v1/segment/embed`: encoder
   MobileSAM; embedding disimpan di cache LRU vision (maks. 2 gambar, kunci sha256) **dan** dikembalikan
   sebagai berkas `.npy` (±4 MB) yang disimpan Laravel, sehingga bila cache vision hilang, Laravel
   mengirim ulang embedding tanpa encode ulang.
2. Setiap klik → `POST …/segment/predict` (sinkron, ≤ 1,5 dtk) dengan titik +/- & kotak → masker.
3. "Hapus objek" = `runs {type:"erase_mask"}` (sama dengan inpaint teks, masker dari SAM/kuas).
4. Gambar pengganti diunggah sebagai aset `overlay_source`; opsional potong latar dengan SAM pada gambar
   pengganti. Transformasi, feather, opasitas, "samakan warna" (transfer statistik mean/std di ruang Lab
   terhadap cincin sekitar area) disimpan di dokumen; komposisi akhir di vision saat ekspor.

### 4.4 Ekspor
`runs {type:"export", format, quality, scale}` → `ExportJob` → vision `/v1/export` menerima: gambar asli,
patch-patch, lapisan teks (parameter), overlay, label, metadata → merender **semua lapisan dari
parameter** (bukan mengandalkan tangkapan kanvas browser) → menyematkan label (dibakar ke piksel bila
aktif) dan metadata → berkas ekspor disimpan sebagai aset `export`, diunduh via
`GET /api/v1/exports/{asset}` (`Content-Disposition: attachment`).

Metadata (dibuat `core/metadata.py`, diverifikasi test dengan pembaca independen):
- XMP: `xmp:CreatorTool="Menimpa <APP_VERSION>"`, `xmp:ModifyDate`, `dc:description="Diedit dengan
  Menimpa (editor meme). Bukan foto/berita asli."`, `Iptc4xmpExt:DigitalSourceType=
  http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia`,
  `xmpMM:History` (stEvt:action="edited", softwareAgent), `menimpa:labelVisible=true|false`,
  `menimpa:schemaVersion=1`.
- JPG: segmen APP1 XMP + EXIF `Software`, `ImageDescription`. PNG: iTXt `XML:com.adobe.xmp` + tEXt
  `Software`, `Comment`.
- Dilarang: path lokal, nama pengguna, id mesin, GPS.

### 4.5 Fitur AI lewat 9router
- **9router** ([decolua/9router](https://github.com/decolua/9router), MIT) adalah proxy AI yang dinyalakan
  pengguna sendiri (`npm i -g 9router`, dasbor `http://localhost:20128`). Menimpa **tidak** menyalakan atau
  menghentikannya; `dev.ps1` dan halaman Status hanya memeriksanya.
- Semua panggilan lewat `NineRouterClient` (Laravel HTTP client) ke `NINEROUTER_BASE_URL`
  (default `http://127.0.0.1:20128/v1`) dengan `Authorization: Bearer <NINEROUTER_API_KEY>` (API key dibuat di
  dasbor 9router). Hanya endpoint standar OpenAI yang dipakai:
  - `GET /v1/models` → daftar model yang tersedia (cache 5 menit) untuk memeriksa bahwa model di `.env` ada;
  - `POST /v1/chat/completions` → vision (konten `image_url` base64) dan LLM "Ide timpaan";
  - "Perbaiki dengan AI": `POST /v1/chat/completions` ke model yang mengeluarkan gambar, atau
    `POST /v1/images/generations` bila model menerima gambar masukan — **dipilih di spike awal T-31**.
- **Ketersediaan** (`NineRouterStatus`): diaktifkan `NINEROUTER_ENABLED`, key terisi, `/v1/models` menjawab
  dalam 2 dtk (hasil di-cache 30 dtk), dan model fitur ada di daftar. Status per fitur dibagikan ke UI sebagai
  boolean saja (tanpa key/URL). Tidak tersedia → tombol AI disembunyikan + alasan di halaman Status.
- **Penyedia OAuth/langganan:** model di `.env` harus dari penyedia yang tersambung lewat OAuth terverifikasi
  di 9router. Menimpa tidak menghitung biaya USD; dialog konfirmasi edit gambar menampilkan model, penyedia,
  ukuran potongan, "Rp0 dari Menimpa — memakai kuota langganan", dan sisa jatah panggilan hari ini.
- **UsageGuard:** menolak panggilan bila jumlah `ai_usage` hari ini untuk fitur itu ≥ `NINEROUTER_DAILY_CALL_LIMIT`.
- Persetujuan pengiriman ke pihak ketiga disimpan per fitur di `app_settings`
  (`consent.ai.vision|llm|image_edit`); teks persetujuan menyebut bahwa 9router meneruskan data ke penyedia.
- "Perbaiki dengan AI": potongan area + masker + instruksi "isi hanya area bermasker, pertahankan sisanya".
  Hasil di-resize ke potongan, **dikomposit hanya di dalam masker**, disimpan sebagai patch varian → terima/tolak.
- Timeout: 30 dtk (vision/LLM), 90 dtk (edit gambar). Retry 1× hanya untuk 5xx/koneksi. Error dipetakan ke
  pesan Indonesia: 9router tidak menyala, 401/403 key salah, 429 / kuota penyedia habis, 5xx/timeout, model
  tidak ada. Key tidak pernah masuk log, respons, atau props Inertia.

## 5. Skema database

Semua tabel InnoDB, `utf8mb4`. ID proyek, asset & run memakai **ULID huruf kecil** (format `HasUlids` Laravel; tak bisa
ditebak, urut waktu).

Catatan implementasi (T-07):
- Kolom yang ditulis `enum(...)` di bawah disimpan sebagai **`varchar`** dan dibatasi oleh **enum PHP** (`app/Enums/*`,
  cast Eloquent). Menambah nilai (mis. `refine` di v0.3) tidak butuh `ALTER TABLE … ENUM`.
- `projects.original_asset_id` **tanpa FK**: `assets.project_id` sudah cascade ke `projects`, dan FK dua arah membuat
  hapus berantai MySQL bermasalah. Kepemilikan asset dijaga `ProjectStorage::find()` dan validator dokumen.
- Label **tidak** disimpan di `projects`; satu-satunya sumber adalah `label` di dokumen editor (§5.1), agar undo/redo
  dan konfirmasi nonaktif per proyek konsisten.

### `projects`
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | char(26) PK | ULID |
| owner_id | bigint null | disiapkan untuk akun kelak; index |
| title | varchar(120) null | default dari tanggal |
| status | enum(`active`,`expired`) | |
| width, height | int unsigned | dimensi gambar asli |
| original_asset_id | char(26) null | merujuk `assets.id` (tanpa FK, lihat catatan) |
| current_revision | int unsigned | nomor revisi aktif (untuk undo/redo) |
| saved_at | timestamp null | **diisi = disimpan permanen atas izin**; null = ikut retensi |
| last_activity_at | timestamp | diperbarui tiap aksi tulis |
| expires_at | timestamp null | `last_activity_at + MENIMPA_RETENTION_HOURS`; null bila saved |
| created_at, updated_at | timestamp | |
Index: `(saved_at, expires_at)`, `owner_id`.

### `assets`
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | char(26) PK | ULID; nama berkas di disk = id |
| project_id | char(26) FK→projects **cascade** | |
| kind | enum(`original`,`mask`,`patch`,`overlay_source`,`overlay_mask`,`render`,`sam_embedding`,`export`,`thumbnail`) | |
| path | varchar(255) | relatif terhadap disk `local` (privat) |
| mime | varchar(50) · bytes bigint · width, height int null · sha256 char(64) | |
| meta | json null | mis. offset patch `{x,y}`, metode inpaint, `low_confidence` |
| created_at | timestamp | |
Index: `(project_id, kind)`.

### `text_regions`
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| project_id | char(26) FK cascade | |
| source | enum(`ocr`,`manual`) | |
| granularity | enum(`line`,`word`,`block`) | `block` = hasil gabungan |
| parent_id | bigint null FK→text_regions | kata → baris, baris → blok |
| polygon | json | 4 titik `[[x,y]×4]` koordinat gambar asli |
| ocr_text | text null · ocr_score | decimal(4,3) null |
| sort_order | int | |
| created_at, updated_at | | |
Index: `(project_id, granularity)`.
Catatan: **pilihan, teks baru, dan gaya tidak disimpan di sini** — itu bagian dokumen editor (revisi),
agar undo/redo konsisten. Tabel ini adalah hasil deteksi (fakta tentang gambar asli).

### `project_revisions`
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | bigint PK | |
| project_id | char(26) FK cascade | |
| seq | int unsigned | unik per proyek |
| document | json | dokumen editor lengkap (lihat §5.1) |
| action | varchar(60) | label aksi untuk riwayat ("Hapus teks", "Ubah warna") |
| created_at | timestamp | |
Unique `(project_id, seq)`. Maks. 200 revisi per proyek (yang tertua dipangkas; minimal 50 tersedia, US-13).
Redo: revisi di atas `current_revision` dibuang saat ada aksi baru setelah undo.
`action` berisi kunci aksi (`create`, `label.move`, …), bukan teks; teks riwayat di `lang/id/editor.php`
`actions` agar siap i18n (T-12).

### `processing_runs`
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | char(26) PK | ULID |
| project_id | char(26) FK cascade | |
| type | varchar(20): `detect`,`mask`,`erase`,`refine`,`erase_mask`,`style`,`font_match`,`render`,`export`,`ai_fix`,`ai_rank`,`ai_ideas` (enum PHP `RunType`) | `refine` = LaMa tahap 2 (§4.1); `mask` = pratinjau masker (T-15); `erase_mask` = Hapus ulang dari masker kuas (T-17) |
| status | enum(`queued`,`running`,`done`,`failed`,`cancelled`,`superseded`) | `superseded` = hasil dibuang karena area sudah diubah |
| progress | tinyint 0–100 | |
| params, result | json | |
| error_code | varchar(60) null · error_message varchar(255) null | pesan aman untuk pengguna |
| timings | json null | ms per tahap (untuk KPI K1) |
| started_at, finished_at, created_at | timestamp | |
Index: `(project_id, created_at)`, `(status)`.

### `fonts`
| Kolom | Tipe | Keterangan |
|---|---|---|
| id | varchar(80) PK | slug dari manifest, mis. `anton-regular` |
| family, style | varchar · weight smallint | font variabel: satu baris per berkas, weight = 400 |
| italic | bool | |
| axes | json null | sumbu variabel, mis. `{"wght":[200,700]}` |
| latin_ext | bool | punya huruf beraksen Latin |
| sha256 | char(64) | isi berkas; versi URL cache & pemicu reset `features` |
| version, designer | varchar null | dari tabel `name` font & METADATA |
| category | enum(`sans`,`serif`,`display`,`handwriting`,`mono`) | |
| file | varchar(255) | relatif `fonts/files/…` |
| license | varchar(40) | `OFL-1.1` / `Apache-2.0` / `UFL-1.0` |
| source_url | varchar(255) | |
| alias_of | json null | font populer yang dipadani, mis. `["Impact"]` |
| features | json null | indeks fitur untuk prafilter |
| enabled | bool | |
Index `(enabled, category)`. Diisi dari `fonts/manifest.json` oleh `menimpa:fonts-sync` (idempoten; entri tidak
valid dilewati & perintah gagal; `enabled` dan `features` dipertahankan kecuali `sha256` berubah; baris yang tidak
lagi ada di manifest dihapus). `dev.ps1` menjalankannya setiap start.

### `app_settings`
`key` varchar(100) PK · `value` json · `updated_at`. Contoh kunci: `terms.accepted_version`,
`terms.accepted_at`, `consent.ai.vision`, `consent.ai.llm`, `consent.ai.image_edit`,
`editor.auto_detect`.

### `ai_usage`
`id` · `project_id` char(26) null (FK **set null**) · `feature` enum(`vision_rank`,`ideas`,`image_edit`) ·
`model` varchar(120) · `input_tokens`, `output_tokens` int null (dari `usage` respons bila ada) · `duration_ms` int ·
`status` enum(`ok`,`error`,`blocked_limit`) · `created_at`. Index `(feature, created_at)`.
Tidak menyimpan isi prompt/gambar.

### Tabel bawaan Laravel
`jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks`, `sessions` (driver sesi `database`), `migrations`.

### 5.1 Dokumen editor (JSON di `project_revisions.document`, `schemaVersion: 1`)
```jsonc
{
  "schemaVersion": 1,
  "patches": [ { "assetId": "…", "x": 120, "y": 40, "source": "lama|cv|flat|ai", "maskAssetId": "…" } ],
  "textLayers": [ {
      "id": "tl_…", "regionIds": [12, 13], "text": "TEKS BARU",
      "quad": [[x,y],[x,y],[x,y],[x,y]],
      "font": { "id": "anton-regular", "candidates": ["anton-regular", "…"], "rankSource": "local|ai" },
      "fill": "#FFFFFF", "stroke": { "color": "#000000", "width": 6 },
      "shadow": { "color": "#00000080", "dx": 2, "dy": 2, "blur": 3 } ,
      "align": "center", "uppercase": true, "tracking": 0, "lineHeight": 1.1,
      "fit": { "mode": "auto", "minSize": 12, "size": 64 },
      "texture": { "enabled": true, "strength": 0.8 },
      "renderAssetId": "…"                  // hasil render server terakhir (cache)
  } ],
  "overlays": [ { "id": "ov_…", "assetId": "…", "maskAssetId": "…", "x": 0, "y": 0, "scale": 1,
                  "rotation": 0, "flipX": false, "feather": 8, "opacity": 1,
                  "colorMatch": true, "texture": { "enabled": true, "strength": 0.6 } } ],
  "label": { "enabled": true, "x": 0.98, "y": 0.98, "anchor": "br", "size": 0.02, "opacity": 0.7,
             "textKey": "editan_parodi" },
  "mask": { "assetId": "…", "appliedAssetId": "…" }   // opsional (T-17), lihat di bawah
}
```
T-17: `patches[].source = "restore"` = lapisan Pulihkan: `assetId` merujuk asset `mask` (potongan, putih = tampilkan
gambar asli) pada posisi `x, y`; editor & ekspor menggambar piksel gambar asli di bawah masker itu, berurutan dengan
patch lain. `mask` (opsional; tidak ada/null pada dokumen lama) = masker hapus seukuran gambar yang disunting kuas
(`assetId`) dan masker yang sudah diterapkan patch (`appliedAssetId`; null = gabungan `maskAssetId` patch non-pulihkan).
"Hapus ulang" berguna bila keduanya berbeda.
Divalidasi di server (`app/Domain/Document/DocumentValidator`) pada setiap simpan: hanya kunci yang dikenal
(kunci lain ditolak), batas jumlah (patch 500, lapisan teks 50, overlay 20), panjang teks (≤ 500 karakter/lapisan),
rentang angka, warna `#RRGGBB[AA]`, ULID huruf kecil, asset id harus milik proyek yang sama, ukuran dokumen ≤ 512 KB,
aturan label (tinggi ≥ 1,5 % tinggi gambar **dan** ≥ 10 px, opasitas ≥ 30 %, `textKey` dari daftar tetap
`editan_parodi|parodi|edited`; `enabled:false` hanya diterima lewat endpoint konfirmasi khusus, atau bila revisi
sebelumnya sudah nonaktif). Batas ada di `config/menimpa.php` (`document`).

Kontrak PHP ↔ TS: `resources/js/types/document.ts` mencerminkan `DocumentSchema`; keduanya dibandingkan dengan
`tests/fixtures/document/contract.json` (nilai tetap, batas, kunci per objek) dan fixture contoh bersama
(`valid-minimal.json`, `valid-full.json`) oleh Pest dan Vitest + vue-tsc.

## 6. Route halaman & endpoint

Tanpa autentikasi di MVP. Semua route melewati middleware `web` (sesi, **CSRF**) dan
`EnsureTermsAccepted` (kecuali `/ketentuan`, `POST /api/v1/terms/accept`, aset font). Akses proyek
melalui `ProjectPolicy` (saat ini selalu `true`) agar otorisasi kelak cukup diubah di satu tempat.
Respons error API: `{ "error": { "code": "…", "message": "…" } }` dengan status HTTP yang sesuai.

### 6.1 Halaman (Inertia)
| Method | Path | Halaman | Keterangan |
|---|---|---|---|
| GET | `/` | Home | unggah/tempel, proyek aktif (sisa waktu) & proyek tersimpan |
| GET | `/proyek/{project}` | Editor | props: proyek, revisi aktif, region, fonts ringkas, fitur AI aktif? |
| GET | `/ketentuan` | Terms | ketentuan + privasi singkat; formulir persetujuan bila belum |
| GET | `/pengaturan` | Settings | retensi (baca saja dari env), persetujuan AI, bersihkan file, provider ONNX |
| GET | `/status` | Status | kesehatan vision, model termuat, waktu terakhir, antrean, 9router (menjawab? model ada?) |
| GET | `/font` | Fonts | pustaka font: cari, filter kategori, pratinjau `FontFace`, padanan & info lisensi |

### 6.2 API JSON (`/api/v1`)
| Method | Path | Input | Output | Sinkron/Job |
|---|---|---|---|---|
| POST | `/terms/accept` | `{version, agree:true}` | 204 | sinkron |
| POST | `/projects` | multipart `image` | `{project}` 201 | sinkron (normalisasi ≤ 1 dtk) |
| GET | `/projects/{p}` | – | proyek + revisi aktif | sinkron |
| DELETE | `/projects/{p}` | – | 204 (hapus berkas & baris) | sinkron |
| POST | `/projects/{p}/save` | `{consent:true}` | `{saved_at}` | sinkron |
| DELETE | `/projects/{p}/save` | – | kembali ikut retensi | sinkron |
| GET | `/projects/{p}/regions` | – | `{regions, detect_run}` | sinkron |
| POST | `/projects/{p}/detect` | – | `{run}` 202 (200 + run yang sama bila deteksi masih berjalan) | **job** `detect` |
| POST | `/projects/{p}/regions` | `{polygon, text?}` (area manual) | `{region_id, regions}` 201 | sinkron |
| PATCH/DELETE | `/projects/{p}/regions/{r}` | `{polygon?, text?}` / – | `{region_id, regions}` / `{regions}` | sinkron |
| POST | `/projects/{p}/regions/merge` | `{region_ids}` (≥ 2, tingkat atas) | `{region_id, regions}` 201 (blok) | sinkron |
| POST | `/projects/{p}/regions/{r}/split` | – | `{region_ids, regions}` | sinkron |
| POST | `/projects/{p}/revisions` | `{base_seq, action, document}` | `{seq}`; 409 bila `base_seq` bukan revisi aktif | sinkron |
| POST | `/projects/{p}/history/undo` · `/redo` | – | `{seq, document}` | sinkron |
| POST | `/projects/{p}/label/disable` | `{confirm:true, acknowledgement:"…"}` | revisi baru | sinkron |
| POST | `/projects/{p}/masks` | multipart `image` (PNG), `purpose: erase\|restore`, `x, y` (restore) | `{asset: {id, width, height, url}}` 201 | sinkron |
| POST | `/projects/{p}/runs` | `{type, params}` | `{run}` 202 | **job** |
| GET | `/runs/{run}` | – | status, progress, result, error | sinkron (polling) |
| POST | `/runs/{run}/cancel` | – | 202 | sinkron |
| POST | `/projects/{p}/segment/embed` | `{asset_id?}` (default asli) | `{ready:true}` | sinkron |
| POST | `/projects/{p}/segment/predict` | `{points:[{x,y,label}], box?}` | asset masker | sinkron |
| POST | `/projects/{p}/overlays` | multipart `image` | asset `overlay_source` | sinkron |
| POST | `/projects/{p}/render-preview` | `{layer}` | asset render (PNG) | sinkron, debounce klien |
| GET | `/assets/{asset}` | – | berkas (cek kepemilikan proyek) | stream |
| GET | `/exports/{asset}` | – | unduhan attachment | stream |
| GET | `/fonts` | `?q=` (≤ 60, cocok nama/padanan) `&category=` | `{fonts:[{id,family,style,weight,italic,axes,category,latin_ext,license,version,designer,source_url,alias_of,url}], aliases:{"Impact":["anton-regular",…]}, categories}` (aktif saja) | sinkron |
| GET | `/fonts/{id}/file` | `?v=<sha256[:12]>` | berkas font; `v` cocok → `max-age=31536000, immutable`, selain itu 1 jam; ETag = sha256; tanpa cek persetujuan | stream |
| POST | `/ai/preflight` | `{feature, project, region/mask}` | `{model, provider, crop_px, calls_left_today, preflight_token}` | sinkron |
| POST | `/projects/{p}/ai/ideas` | `{region_ids, language}` | run (`ai_ideas`) | job |
| POST | `/projects/{p}/ai/rank-fonts` | `{text_layer_id}` | run (`ai_rank`) | job |
| POST | `/projects/{p}/ai/fix` | `{mask_asset_id, preflight_token}` | run (`ai_fix`) | job |
| POST | `/settings/consents` | `{feature, granted}` | 204 | sinkron |
| PATCH | `/settings` | `{auto_detect?, mask_dilate?}` | `{settings}` | sinkron |
| GET | `/maintenance/prune-preview` | – | `{files, bytes, projects}` | sinkron |
| POST | `/maintenance/prune` | `{confirm:true}` | ringkasan | sinkron |
| GET | `/status` | – | status vision/antrean/9router | sinkron |

Endpoint `/ai/*` dilindungi `EnsureNineRouterAvailable` (404 bila nonaktif, 503 `ai_unavailable` bila 9router
tidak menjawab) dan pengecekan persetujuan (403 `consent_required`). `ai/fix` mensyaratkan `preflight_token`
(berlaku 10 menit) dari `/ai/preflight`, sehingga edit gambar tidak bisa terjadi tanpa dialog konfirmasi.

Retensi (T-10): sumber kebenaran adalah `last_activity_at` + `MENIMPA_RETENTION_HOURS`; `expires_at` ditulis
ulang setiap proyek disentuh dan hanya untuk tampilan. Semua route ber-`{project}` memakai middleware
`project.activity` (404 bila kedaluwarsa walau belum dibersihkan, lalu memperpanjang masa simpan sebelum
controller berjalan). `menimpa:prune` menghapus proyek kedaluwarsa yang tidak disimpan (`--all`: semua yang
tidak disimpan) beserta folder proyek yatim yang berkas terbarunya > 60 menit; proyek tersimpan tidak pernah
dihapus prune. Pratinjau dan eksekusi memeriksa ulang kelayakan setiap proyek.

Deteksi (T-13): `POST /projects` memulai run `detect` bila pengaturan `detect.auto` aktif (default) dan
menjawab `detect_run_id`. Run `detect` (`App\Runs\Handlers\DetectText`) mengganti seluruh area `source=ocr`
dalam satu transaksi (area manual tetap) dan menghasilkan `{lines, words}`; `timings` memuat `read_ms`,
`vision_ms`, `save_ms`, plus `ocr_decode_ms`/`ocr_det_ms`/`ocr_rec_ms` dari vision. Region dikirim sebagai
`{id, source, granularity, parent_id, polygon, text, score}`; pilihan area adalah status UI (bukan revisi).
Vision `/v1/detect` (multipart `image`) menjawab `{width, height, lines: [{polygon, text, score, words: [...]}],
timings}`; poligon 4 titik (tl, tr, br, bl) dalam piksel gambar asli. Kata diturunkan dari posisi langkah
CTC ± setengah jarak antarhuruf. Baris tanpa huruf/angka atau skor < 0,5 dibuang (bentuk besar seperti
lingkaran kadang terbaca "©"). Model belum diunduh → 422 `model_missing`; slot berat penuh > 5 dtk → 503
`busy`.

Kuas masker (T-17): `POST /masks` menyimpan asset `mask` (`purpose=erase`: seukuran gambar; `restore`: potongan
yang harus muat di gambar pada `x, y`; maks. 8 MB; PNG diperiksa dari isi). Editor lalu menyimpan revisi biasa
(`mask.add`, `mask.subtract`, `mask.restore`), jadi satu sapuan = satu langkah undo. "Hapus ulang" =
`POST /runs {type:"erase_mask", params:{method?: auto|cv|flat, color?}}` (`App\Runs\Handlers\EraseMask`): vision
`/v1/inpaint` dengan bagian `previous` (masker yang sudah diterapkan) hanya mengisi kelompok di dekat piksel yang
berubah dan mengembalikan `restores`; revisi baru `erase_mask` = entri pulihkan lalu patch baru, `mask.appliedAssetId`
= masker yang dipakai. `result {revision, patches, restores, changed: {added, removed}, refine_run_ids}`; Otomatis →
run `refine` dengan `previous_asset_ids` (LaMa memilih kelompok yang sama). Masker belum berubah → galat
`mask_unchanged`. Run `erase` biasa memperbarui `mask` dokumen (bila ada) lewat vision `/v1/mask/union`.

Hapus teks (T-16): `POST /runs {type:"erase", params:{regions: [{id, method: auto|cv|flat, color?: "#rrggbb"}]
(1–50), dilate?}}` atau `{all: true, method?, color?}` ("Hapus semua teks": semua baris terdeteksi; bila belum ada
area, `/v1/pipeline/detect-and-mask` dan baris OCR ikut disimpan) → run `erase` (`EraseRegions`). Area
dikelompokkan per metode+warna; per kelompok satu masker (`/v1/mask/text`, asset `mask` `meta.purpose = erase`)
dan satu panggilan `/v1/inpaint` (`cv_ns` atau `flat`); semua patch (asset `patch`) masuk ke **satu** revisi baru
`erase`. `result {revision, patches, regions: [{id, method}], detected_lines, refine_run_ids}`; tiap kelompok
Otomatis memicu run `refine` `{erase_run_id, mask_asset_id, patch_asset_ids}` di antrean `refine` →
`result {revision, patches, replaced}` atau status `superseded` dengan `result {reason: "area_changed"}`.
Galat: `regions_changed`, `nothing_to_erase` (masker kosong/tidak ada teks), `document_full`. Editor memuat ulang
dokumen setelah tiap run (gambar patch dipramuat dulu agar teks asli tidak sempat terlihat) dan menampilkan
"sedang dihaluskan…" selama run `refine` aktif (juga setelah muat ulang: prop `erasing`).
Vision `/v1/inpaint` (multipart `image` + `mask` PNG grayscale seukuran gambar + `params {method, color?,
feather 0–4 (bawaan 2), strategy? square|resize|tiles}`) menjawab JSON `{width, height, method, strategy,
patches: [{x, y, width, height, pixels, png (RGBA base64; alfa 0 di luar masker ber-feather)}], timings
{decode_ms, inpaint_ms, encode_ms, lama_runs}}`. `/v1/pipeline/detect-and-mask` (`image` + `params {dilate}`)
menjawab PNG masker + `X-Result {width, height, dilate, lines (seperti /v1/detect), regions, timings}`.

Masker teks (T-15): `POST /runs {type:"mask", params:{region_ids (1–50), dilate? (0–32)}}` → run `mask`
(`App\Runs\Handlers\BuildMask`). Blok dipecah ke baris anggotanya; semua baris lain di gambar dikirim sebagai
`avoid`. Hasil = asset `mask` (PNG grayscale seukuran gambar, `meta.purpose = preview`, hanya 3 terbaru per proyek
yang disimpan) dan `result {asset_id, url, width, height, dilate, regions: [{id, low_confidence, parts, background}]}`.
`dilate` bawaan dari pengaturan `mask.dilate` (3 px). Area yang sudah berubah/terhapus → galat `regions_changed`.
Vision `/v1/mask/text` (multipart `image` + `params {regions: [{id, polygon}], avoid, dilate}`) menjawab PNG +
`X-Result {width, height, dilate, regions: [{id, bbox, low_confidence, reason, parts, background, pixels}], timings}`.
Algoritme: permukaan latar kuadratik dipas dari pita di luar poligon (latar gradien), k-means (k=6) pada selisih
Lab di sekitar huruf, klaster yang jarang muncul di pita latar = teks (isi, outline, bayangan/glow); komponen yang
tidak menyentuh poligon dibuang. Fallback kotak (`low_confidence`, `reason` = `too_small` | `no_contrast` |
`unclear` | `no_background`) bila tinggi < 10 px, kontras < 10 ΔE, atau cakupan < 4 % / > 92 % poligon.
Dilasi besar memakai distance transform. Waktu tercatat sebagai `mask_decode_ms`, `mask_ms`, `mask_encode_ms`.

Area manual (T-14): semua perubahan area menjawab daftar lengkap `regions` terbaru. Poligon divalidasi:
4 titik numerik di dalam gambar, luas ≥ 16 px², sisi tidak bersilangan (pesan di `editor.region_errors`).
Area kata tidak dapat diubah titiknya; mengubah titik baris membuang kata-katanya. Perubahan area tidak
masuk riwayat undo.

Revisi (T-12): `POST /revisions`, `history/undo|redo`, dan `GET /projects/{p}` menjawab `{history: {seq, document,
action, undo: {available, action, steps}, redo: {…}}}`; 409 (`revision_conflict`, `nothing_to_undo`,
`nothing_to_redo`) juga membawa `history` terbaru. `base_seq` wajib saat simpan dan opsional saat undo/redo.
Setiap operasi mengunci baris proyek (`SELECT … FOR UPDATE`).

Run (T-11): satu job `ProcessRun` untuk semua jenis; isi per jenis = `App\Runs\RunHandler` yang didaftarkan
di `RunRegistry` beserta nama antreannya (`refine` untuk LaMa). `POST /runs` memvalidasi `params` dengan aturan
handler (≤ 16 KB) dan menolak jenis tanpa handler (422 `run_type_unsupported`). Bentuk run untuk browser:
`{id, project_id, type, status, progress, result (hanya saat done), error {code, message}, timings, created_at,
started_at, finished_at}`; `params` tidak dikirim balik. `GET /runs/{run}` & `cancel` memeriksa `ProjectPolicy`
dan retensi lewat proyek pemilik, tanpa memperpanjang masa simpan. Galat vision sementara diulang sekali di job;
`$tries = 1` dan `DB_QUEUE_RETRY_AFTER` (180) > timeout job (120). `GET /api/v1/status` dibatasi 30/menit.

Batas ukuran body: unggahan 10 MB (PHP `upload_max_filesize`/`post_max_size` ≥ 12M — dicek oleh
`setup.ps1` dan halaman status).

### 6.3 Layanan vision (`http://127.0.0.1:8100`, header `X-Vision-Token` wajib kecuali `/health`)
| Method | Path | Ringkasan |
|---|---|---|
| GET | `/health` | versi, model termuat, provider, RAM |
| POST | `/v1/image/normalize` | dekode aman, orientasi EXIF, buang metadata, sRGB, cek dimensi |
| POST | `/v1/detect` | OCR → baris & kata |
| POST | `/v1/mask/text` | masker per huruf per area (+ `low_confidence`) |
| POST | `/v1/inpaint` | `method: lama|cv_telea|cv_ns|flat`, mengembalikan patch + offset; `previous` (T-17) = hapus ulang: hanya kelompok yang berubah + `restores` |
| POST | `/v1/pipeline/detect-and-mask` | gabungan untuk jalur cepat |
| POST | `/v1/mask/union` | gabungan beberapa masker seukuran (`masks` berulang) → PNG 0/255 (T-17) |
| POST | `/v1/style/estimate` | atribut gaya per area |
| POST | `/v1/fonts/index` · `/v1/fonts/match` | bangun indeks fitur · top-k kandidat |
| POST | `/v1/render/text` | render lapisan teks (shaping, stroke, bayangan, perspektif, tekstur) |
| POST | `/v1/segment/embed` · `/v1/segment/predict` | MobileSAM |
| POST | `/v1/export` | komposisi akhir + label + metadata |

Catatan implementasi `/v1/image/normalize` (T-09): batas dimensi dikirim Laravel per permintaan
(`params.max_side`, `params.max_pixels`, dari `config/menimpa.php`) dan dijepit batas keras vision
(8192 px / 40 MP); dimensi diperiksa dari header sebelum piksel didekode. Keluaran PNG dibangun ulang dari
piksel mentah sehingga tidak membawa iCCP/eXIf/tEXt apa pun; ringkasan (`width`, `height`, `source_format`,
`removed_gps`, `exif_orientation`, `duration_ms`, …) di header `X-Result`. Kode penolakan 422:
`unsupported_format`, `corrupt_image`, `image_too_large`, `animated_image`; Laravel memetakan ke pesan
`lang/id/upload.php` dan memberi 503 `vision_unavailable` bila vision mati/salah token.

Catatan implementasi `/v1/style/estimate` (T-20): masukan `image` + `params`
`{groups:[{id, lines:[{id, polygon, text?}]}], avoid}` (≤ 50 kelompok, ≤ 100 baris); satu kelompok = satu
lapisan teks (blok = barisnya). Keluar JSON `{width, height, groups:[{id, low_confidence, reason, fill,
stroke:{color,width}|null, shadow:{color,dx,dy,blur}|null, letter_height, font_size, tracking, line_height,
rotation, quad, align, uppercase, background, lines}], timings}`. Semantik: `quad` = [kiri-atas, kanan-atas,
kanan-bawah, kiri-bawah] yang membatasi isi huruf saja; `rotation` derajat, positif searah jarum jam
(y ke bawah, sama dengan Konva); `stroke.width` = tebal outline yang terlihat di luar isi (px);
`shadow.blur` = shadowBlur kanvas ≈ 2σ; `line_height` relatif terhadap `font_size`. Laravel
(`EstimateStyle`) menjepit nilai ke rentang dokumen dan menulis revisi `style`; font bawaan lapisan baru
dari `menimpa.default_font` (cadangan: font aktif pertama).

Format pertukaran: `multipart/form-data` (berkas PNG + bagian `params` JSON) masuk; keluar JSON +
berkas dalam multipart, atau PNG langsung dengan metadata di header `X-Result`. Batas waktu dari
Laravel: 30 dtk (umum), 60 dtk (ekspor). Vision menolak permintaan paralel melebihi `VISION_MAX_CONCURRENCY`
(default 1 untuk model berat) dengan 503 agar RAM tidak meledak; job Laravel mencoba ulang.

## 7. Autentikasi & otorisasi

| Peran | MVP | Kelak (bila dipublikasikan) |
|---|---|---|
| Pengguna lokal | Tanpa login; semua proyek dapat diakses. Batasan keamanan = akses jaringan: Laravel & vision hanya di `127.0.0.1` | Laravel Fortify/Breeze + `owner_id`; `ProjectPolicy` cek `owner_id`; rate limit per pengguna pada `runs` & `ai/*` |
| Layanan vision | Token bersama `VISION_TOKEN` | Tetap token / mTLS |

Kontrol tambahan meski single-user: CSRF, Form Request, `ProjectPolicy` di semua route proyek,
endpoint berkas memeriksa asset milik proyek, ULID tak tertebak, tidak ada route yang menyajikan path bebas.
Mode LAN (`MENIMPA_ALLOW_LAN=true`) membuat `dev.ps1` mengikat `0.0.0.0` dan menampilkan banner
peringatan di UI; default mati.

## 8. Variabel environment (tanpa nilai asli)

```dotenv
# Laravel
APP_NAME=Menimpa
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000
APP_VERSION=0.1.0
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=menimpa
DB_USERNAME=root
DB_PASSWORD=
QUEUE_CONNECTION=database
SESSION_DRIVER=database
CACHE_STORE=database
FILESYSTEM_DISK=local
LOG_CHANNEL=daily

# Menimpa
MENIMPA_RETENTION_HOURS=24
MENIMPA_MAX_UPLOAD_MB=10
MENIMPA_MAX_SIDE_PX=4096
MENIMPA_MAX_MEGAPIXELS=16
MENIMPA_TERMS_VERSION=1
MENIMPA_ALLOW_LAN=false
MENIMPA_FONTS_DIR=fonts

# Vision
VISION_URL=http://127.0.0.1:8100
VISION_TOKEN=                       # string acak panjang, sama di vision/.env
VISION_TIMEOUT_SECONDS=30
VISION_EXPORT_TIMEOUT_SECONDS=60
VISION_REFINE_TIMEOUT_SECONDS=100         # LaMa tahap 2 (run refine), maks 110

# vision/.env (dibaca layanan Python)
# VISION_HOST=127.0.0.1  VISION_PORT=8100  VISION_TOKEN=
# VISION_PROVIDER=cpu|directml  VISION_THREADS=0 (0=otomatis)  VISION_MAX_CONCURRENCY=2 (dev.ps1 memaksa >= 2)
# MENIMPA_FONTS_DIR=../fonts  VISION_MODELS_DIR=./models

# 9router (opsional; proxy AI lokal yang dinyalakan pengguna)
NINEROUTER_ENABLED=false
NINEROUTER_BASE_URL=http://127.0.0.1:20128/v1
NINEROUTER_API_KEY=                         # dibuat di dasbor 9router
NINEROUTER_MODEL_VISION=                    # model dari penyedia OAuth/langganan, mis. "<prefix>/<model>"
NINEROUTER_MODEL_LLM=
NINEROUTER_MODEL_IMAGE_EDIT=
NINEROUTER_TIMEOUT_SECONDS=30
NINEROUTER_IMAGE_EDIT_TIMEOUT_SECONDS=90
NINEROUTER_DAILY_CALL_LIMIT=50              # per fitur per hari; melindungi kuota langganan
```

## 9. Skrip lokal

### `scripts/dev.ps1`
1. Cek prasyarat: `php -v` (≥ 8.3), `node -v`, `uv --version`, MySQL Laragon menjawab di `DB_PORT`,
   model ada & checksum valid (cepat: ukuran + sha256 di cache `.verified`), dan — bila `NINEROUTER_ENABLED=true` —
   9router menjawab di `NINEROUTER_BASE_URL` (hanya peringatan; 9router tidak dinyalakan/dihentikan oleh skrip).
2. Cek port **8000, 5173, 8100** dengan `Get-NetTCPConnection -State Listen`; bila terpakai, tampilkan
   PID & nama proses lalu keluar dengan kode ≠ 0 (tidak membunuh proses orang lain).
3. Jalankan `php artisan menimpa:prune` sekali.
4. Nyalakan sebagai proses latar (`Start-Process` dengan `-PassThru`, log ke `storage/logs/dev-*.log`):
   `php artisan serve --host=127.0.0.1 --port=8000` · `npm run dev` · `php artisan queue:work --sleep=1
   --tries=2 --timeout=120` · `php artisan schedule:work` · `uv run --directory vision python -m
   menimpa_vision` (host/port dari `vision/.env`; app dibuat lewat `create_app()`).
5. Tunggu `/health` vision & `/up` Laravel, cetak URL, lalu menunggu Ctrl+C → hentikan **hanya PID yang
   dimulainya**. Opsi: `-NoVite` (pakai build), `-DirectML`, `-UseLaragonWeb` (lewati `artisan serve`
   bila vhost Laragon dipakai).

Catatan: server bawaan PHP (`artisan serve`) memproses satu permintaan sekaligus di Windows. Karena operasi
berat berjalan di antrean dan endpoint sinkron dibatasi ≤ 3 dtk, ini cukup untuk satu pengguna; bila
terasa tersendat, `-UseLaragonWeb` memakai Apache Laragon.

### `scripts/download-models.ps1`
Membaca `vision/models/models.toml` (nama, URL, sha256, ukuran, lisensi), mengunduh ke berkas `.part`,
memverifikasi SHA-256, lalu mengganti nama; berkas yang sudah valid dilewati; gagal keras bila checksum
tidak cocok. URL & checksum diisi di T-05 dari sumber resmi.

## 10. Strategi test, CI/CD, dan lingkungan

### 10.1 Test
| Lapisan | Alat | Cakupan utama |
|---|---|---|
| PHP unit/feature | Pest + `Http::fake` + `Storage::fake` | validasi unggahan (magic bytes, ukuran, dimensi, WebP animasi), dokumen editor & aturan label, undo/redo & konflik 409, retensi & `menimpa:prune`, persetujuan ketentuan, guard 9router (nonaktif → 404, tidak menjawab → 503, tanpa consent → 403, batas panggilan harian, preflight_token), mapping error vision/9router (`Http::fake`), key tidak bocor ke props/log |
| JS unit | Vitest | store dokumen & riwayat, `fit-text`, geometri quad, warna, polling/backoff |
| Python | pytest | masker teks pada gambar sintetis (IoU vs kunci), inpaint hanya mengubah area bermasker, render teks (ukuran/fit/diakritik), penulisan & pembacaan ulang metadata XMP/EXIF/PNG, label tercetak, normalisasi membuang GPS. Test yang butuh model asli ditandai `@pytest.mark.models` |
| E2E | Playwright (Chromium, viewport 1366 & **360**) | alur unggah → deteksi → hapus → ketik → ekspor dengan vision **tiruan** (stub FastAPI kecil berisi respons tetap); dialog label; halaman ketentuan; cek aksesibilitas dengan `@axe-core/playwright` |
| Kualitas | `vision/qa/make_qa_set.py` + `vision/qa/run_benchmark.py` | set uji 31 gambar sintetis berkunci (+ foto lokal opsional): waktu per tahap (K1/K1b), K5, MAE & sisa teks terhadap latar asli, lembar rubrik `docs/qa/<versi>.md`; dijalankan manual tiap rilis, bukan di CI (pytest hanya menguji manifest, generator, dan metrik) |
| Font | test CI | setiap font di manifest punya berkas, lisensi yang diizinkan, dan entri di `LICENSES.md` |

### 10.2 CI (GitHub Actions, berlaku setelah repo dibuat)
- Job `web` (ubuntu): `composer install` → Pint `--test` → Larastan → Pest (MySQL service) →
  `npm ci` → ESLint → `vue-tsc --noEmit` → Vitest → `npm run build` → `composer audit` & `npm audit --omit=dev`.
- Job `vision` (ubuntu + windows): `uv sync --frozen` → Ruff → Pyright → pytest `-m "not models"` → `pip-audit`.
- Job `scripts` (windows): PSScriptAnalyzer untuk `scripts/*.ps1`.
- Job `e2e` (ubuntu): Laravel + vision tiruan + Playwright.
- Tidak ada CD: aplikasi lokal; "rilis" = tag git + catatan QA.

### 10.3 Lingkungan
| Lingkungan | Keterangan |
|---|---|
| **local-dev** | `dev.ps1`, Vite dev server, `APP_DEBUG=true` |
| **local-prod** | mesin sama, `npm run build`, `APP_ENV=production`, `APP_DEBUG=false`, `php artisan optimize`; dipakai untuk mengukur KPI dan pemakaian sehari-hari |
| staging / production publik | **tidak ada** di MVP (di luar cakupan); §6.8 PRD menyiapkan jalurnya |

## 11. Keputusan & risiko teknis

| # | Keputusan | Alternatif yang ditolak | Alasan |
|---|---|---|---|
| D1 | Polling status run | Reverb/WebSocket | Satu proses lebih sedikit di Windows; latensi 400 ms cukup |
| D2 | Dokumen editor + revisi JSON, raster imutabel | Simpan gambar penuh tiap langkah | Undo murah, ruang disk kecil |
| D3 | Ekspor dirender ulang di vision dari parameter | Tangkapan kanvas Konva | Resolusi penuh, render identik dengan pratinjau server, metadata & label terjamin |
| D4 | uharfbuzz + skia-python | Pillow saja | Kerning & stroke rapi; dikonfirmasi spike T-06 (`docs/spikes/T-06.md`): Pillow di Windows tanpa raqm tidak ber-kerning; Linux butuh `libegl1 libgl1` |
| D5 | Inpaint per potongan 512 | Inpaint seluruh gambar | Syarat K1 < 5 dtk di CPU |
| D6 | Font di-commit ke repo | Diunduh skrip | Permintaan "dibundel" + lisensi tercatat di repo; ±50 MB masih wajar |
| D7 | Operasi interaktif kecil sinkron, berat lewat antrean | Semua lewat antrean | Klik SAM perlu respons < 1,5 dtk tanpa jeda antrean |
| D8 | AI opsional lewat 9router lokal (OAuth/langganan) | OpenRouter | Permintaan pemilik produk (11 Des 2026); satu endpoint lokal kompatibel OpenAI, tanpa tagihan per token dari Menimpa |

Risiko teknis yang perlu dibuktikan lebih awal (dijadikan tugas *spike* di TASKS):
1. K1 di mesin acuan (OCR + masker + LaMa) — ukur di T-06.
2. Kualitas masker per huruf untuk outline tebal & bayangan.
3. Ketersediaan & kecocokan ONNX LaMa / MobileSAM dengan ONNX Runtime terbaru + DirectML.
4. skia-python + uharfbuzz di Windows Python 3.12 (wheel tersedia & stabil).
5. Model di 9router (penyedia OAuth) yang benar-benar bisa mengeluarkan gambar dari gambar + masker (awal T-31).

## Riwayat perubahan

| Versi | Tanggal | Perubahan | Persetujuan |
|---|---|---|---|
| 0.1 | 10 Des 2026 | Draf awal | Gerbang 2 ✅ |
| 0.1+ | 10–11 Des 2026 | Penyesuaian saat T-02/T-03 (vision dijalankan `python -m menimpa_vision`, platform PHP 8.3) | lewat PR #1–#3 |
| 0.2 | 11 Des 2026 | OpenRouter → 9router (§1, §3, §4.5, §5 `ai_usage`/`app_settings`, §6.2 `/ai/preflight`, §8 env `NINEROUTER_*`, §9, §10, §11 D8) | ✅ 11 Des 2026 |
| 0.3 | 11 Des 2026 | Hasil spike T-05: hapus dua tahap (cepat → LaMa di antrean `refine`), tabel anggaran terukur, pengaturan ONNX (§4.1) | ✅ 11 Des 2026 |
| 0.3+ | 11 Des 2026 | Penyesuaian implementasi T-07 (§5): enum = varchar + enum PHP, `original_asset_id` tanpa FK, label hanya di dokumen, `refine`/`superseded`, ULID huruf kecil, aturan validasi dokumen & kontrak PHP ↔ TS | lewat PR T-07 |
| 0.3+ | 12 Des 2026 | Implementasi T-11 (§6.2): `ProcessRun` + `RunRegistry`, bentuk JSON run, kode galat vision aman, `DB_QUEUE_RETRY_AFTER` 180 | lewat PR T-11 |
| 0.3+ | 12 Des 2026 | Implementasi T-12 (§5, §6.2): `action` revisi = kunci aksi, bentuk jawaban `history` untuk revisi/undo/redo | lewat PR T-12 |
| 0.3+ | 12 Des 2026 | Implementasi T-13 (§6.2): `POST /projects/{p}/detect`, `PATCH /settings`, bentuk `/v1/detect` & `regions`, kode `model_missing` | lewat PR T-13 |
| 0.3+ | 12 Des 2026 | Implementasi T-14 (§6.2): `regions/{r}/split`, jawaban `{regions}` untuk perubahan area, `text` menggantikan `ocr_text` di masukan | lewat PR T-14 |
| 0.3+ | 12 Des 2026 | Implementasi T-15 (§4.1, §5, §6.2): run `mask` + asset pratinjau, bentuk `/v1/mask/text`, `PATCH /settings {mask_dilate}`, anggaran masker terukur | lewat PR T-15 |
| 0.3+ | 13 Des 2026 | Implementasi T-16 (§4.1, §6.2): strategi potongan LaMa (persegi + gabung), run `erase`/`refine` + `superseded`, bentuk `/v1/inpaint` & `/v1/pipeline/detect-and-mask`, `VISION_REFINE_TIMEOUT_SECONDS`, K1/K1b terukur | lewat PR T-16 |
| 0.3+ | 13 Des 2026 | Implementasi T-17 (§5.1, §6.2): kunci dokumen `mask`, sumber patch `restore`, bentuk `POST /masks`, run `erase_mask`, vision `/v1/inpaint` `previous` + `/v1/mask/union` | lewat PR T-17 |
| 0.3+ | 13 Des 2026 | Implementasi T-19 (§3, §5, §6): kolom `fonts` tambahan, `sources.json` + `build_fonts`, halaman `/font`, bentuk `GET /fonts` & URL berkas berversi | lewat PR T-19 |
| 0.3+ | 13 Des 2026 | Implementasi T-18 (§10.1, struktur folder): set uji sintetis berkunci `qa-set/` + `make_qa_set.py`, benchmark `run_benchmark.py` → `docs/qa/<versi>.md` | lewat PR T-18 |
| 0.3+ | 13 Des 2026 | Implementasi T-20 (§4.2, §6.3): run `style` dipicu "Timpa teks" (bukan otomatis setelah hapus), bentuk & semantik `/v1/style/estimate`, `menimpa.default_font` | lewat PR T-20 |
