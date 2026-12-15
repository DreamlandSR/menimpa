# Rencana Tugas: Menimpa
Versi: 0.3 · Tanggal: 11 Desember 2026 · Acuan: `docs/PRD.md` v0.3, `docs/ARSITEKTUR.md` v0.3 (v0.1 lolos Gerbang 1 & 2)

> Perubahan 11 Des 2026: integrasi AI opsional OpenRouter → **9router** (T-29 – T-31 ditulis ulang). Konfigurasi
> `config/services.php` dan `.env.example` sudah diganti ke `NINEROUTER_*` pada PR perubahan ini.

Aturan: satu tugas = satu PR (branch `feat/T-xx-…` / `fix/T-xx-…`), dikerjakan berurutan kecuali
dinyatakan lain. Setiap PR wajib lolos lint, type-check, test, build. Status: `todo | doing | review | done`.

## Peta urutan

| Tahap | Tugas |
|---|---|
| 0. Fondasi & CI | T-01 – T-03 |
| 1. Spike risiko teknis | T-04 – T-06 |
| 2. Inti data & sesi (tanpa auth; pengganti: ketentuan + kebijakan) | T-07 – T-11 |
| 3. Editor & jalur hapus teks | T-12 – T-18 |
| 4. Gaya & render teks | T-19 – T-24 |
| 5. Ekspor & pengaman | T-25 – T-26 |
| 6. Ganti visual | T-27 – T-28 |
| 7. 9router (opsional) | T-29 – T-31 |
| 8. QA & polish | T-32 – T-33 |

---

## Tahap 0 — Fondasi & CI

## T-01: Setup repo web, alat kualitas, dan CI web
- Status: review
- User story: — (fondasi)
- Kriteria penerimaan:
  - [x] `git init`, `.gitignore` (vendor, node_modules, `.env`, `storage/*`, `vision/models/*` kecuali `models.toml`, `vision/.venv`)
  - [x] Laravel 13 + Inertia + Vue 3 + TypeScript + Tailwind 4 terpasang; halaman `/` menampilkan placeholder berbahasa Indonesia, `lang="id"`
  - [x] Pint, Larastan (level 6), ESLint + Prettier, `vue-tsc`, Pest, Vitest terkonfigurasi; masing-masing punya minimal 1 test/cek yang lulus
  - [x] Skrip npm: `lint`, `typecheck`, `test`, `build`; README dasar (prasyarat Laragon, PHP ≥ 8.3, Node, uv)
  - [x] `.env.example` berisi seluruh variabel ARSITEKTUR §8 tanpa nilai rahasia; `config/menimpa.php` & `config/services.php` membaca variabel tersebut
  - [x] `.github/workflows/ci.yml` job `web`: lint → type → Pest (MySQL service) → Vitest → build → `composer audit` & `npm audit --omit=dev` — lulus di GitHub Actions (run 48532682296, 10 Des 2026)
  - [x] Versi pustaka terkunci di lockfile dan dicatat di README
- Catatan teknis: dipasang manual di atas `laravel/laravel` (bukan starter kit) agar tidak membawa auth & komponen yang tak dipakai. Session/cache/queue driver `database`. Test PHP lokal memakai SQLite memori; CI memakai MySQL 8. Model `User` & migrasi `users` bawaan Laravel masih ada — ditinjau di T-07.

## T-02: Kerangka layanan vision + CI vision
- Status: review
- User story: US-23 (sebagian)
- Kriteria penerimaan:
  - [x] `vision/` dengan `pyproject.toml` (Python 3.12), `uv.lock`, extra `cpu` dan `directml` yang saling eksklusif
  - [x] FastAPI `GET /health` (versi, provider tersedia, model termuat = kosong) ; middleware `X-Vision-Token` → 401 bila salah/kosong (kecuali `/health`)
  - [x] Konfigurasi dari `vision/.env`; default bind `127.0.0.1:8100`
  - [x] Ruff, Pyright, pytest terkonfigurasi; test token & health lulus
  - [x] CI job `vision` (ubuntu + windows): `uv sync --frozen` → ruff → pyright → `pytest -m "not models"` → pip-audit — lulus di GitHub Actions ubuntu & windows (PR #1, run 48538797649)
- Catatan teknis: struktur paket sesuai ARSITEKTUR §3; `runtime/sessions.py` menyiapkan pemuatan model malas (belum ada model). Dijalankan dengan `python -m menimpa_vision` (app dari `create_app()`). Tanpa `VISION_TOKEN` layanan gagal-tertutup (503). Bind non-loopback ditolak kecuali `VISION_ALLOW_LAN=true`. `/docs` & OpenAPI dimatikan.

## T-03: Skrip PowerShell `setup.ps1` dan `dev.ps1`
- Status: review
- User story: US-23
- Kriteria penerimaan:
  - [x] `setup.ps1`: cek PHP ≥ 8.3, ekstensi PHP yang dibutuhkan, `upload_max_filesize`/`post_max_size` ≥ 12M, Node, uv, MySQL; `composer install`, `npm ci`, `uv sync`, salin `.env` bila belum ada, `key:generate`, buat `VISION_TOKEN` acak di kedua `.env`, database dibuat bila belum ada (`menimpa:ensure-database`), `migrate`
  - [x] `dev.ps1`: cek port 8000/5173/8100 dengan `Get-NetTCPConnection`; bila bentrok tampilkan PID+nama proses lalu keluar ≠ 0
  - [x] Menyalakan 5 proses (serve, vite, `queue:work --sleep=1 --tries=2 --timeout=120`, `schedule:work`, vision `python -m menimpa_vision`), log ke `storage/logs/dev-*.log`, menunggu `/up` & `/health`, mencetak URL
  - [ ] Ctrl+C menghentikan hanya PID yang dimulai skrip (beserta proses anaknya); opsi `-NoVite`, `-DirectML`, `-UseLaragonWeb` — jalur "proses mati tak terduga" diuji otomatis dan Ctrl+C diuji manual oleh pemilik (berhasil); **opsi `-NoVite`/`-DirectML`/`-UseLaragonWeb` belum diuji**
  - [ ] Tanpa `&&`; lolos PSScriptAnalyzer (0 temuan) + 23 test Pester; CI job `scripts` (windows) ditulis — **belum dijalankan di GitHub**
- Catatan teknis: `Start-Process -PassThru`; simpan daftar PID di variabel, `try/finally` untuk penghentian; `taskkill /T` karena `artisan serve`, `npm` memulai proses anak. Fungsi bersama di `scripts/lib/Menimpa.psm1`. Ditemukan saat uji: lockfile awal butuh PHP >= 8.4.1 → `composer.json` `config.platform.php = 8.3.0` (Symfony turun ke 7.4) dan CI web diuji di PHP 8.3 & 8.4.

---

## Tahap 1 — Spike risiko teknis
Hasil setiap spike dicatat di `docs/spikes/T-xx.md` (temuan, angka, keputusan). Bila hasil memaksa perubahan desain, perbarui ARSITEKTUR/PRD dulu (minta persetujuan) sebelum lanjut.

## T-04: Sumber model, lisensi, dan skrip unduh berchecksum
- Status: review
- User story: US-23
- Kriteria penerimaan:
  - [x] Sumber resmi/terpercaya untuk: PP-OCR det + rec Latin (ONNX, via RapidOCR), LaMa ONNX (512), MobileSAM encoder + decoder ONNX — URL, SHA-256, ukuran, **lisensi terverifikasi dari sumber**, dicatat di `vision/models/models.toml` dan `vision/models/README.md`
  - [x] `download-models.ps1` (+ modul Python) mengunduh ke `.part`, memverifikasi SHA-256, rename; melewati berkas valid; gagal keras bila checksum salah (ada test dengan server lokal tiruan)
  - [x] `/health` melaporkan model yang ada & valid (`models[].state`: missing/invalid/unverified/valid, `models_ready`)
- Catatan teknis: bila lisensi suatu model ternyata tidak bebas, berhenti dan laporkan sebelum memilih pengganti.
- Keputusan: OCR = PP-OCRv5 det mobile + rec Latin mobile (hosting resmi RapidOCR di ModelScope, tag v3.10.0; kamus karakter tertanam di ONNX). LaMa = `Carve/LaMa-ONNX` `lama_fp32.onnx` (input tetap 512). MobileSAM = ekspor `Acly/MobileSAM` (encoder + decoder multi). Varian `lama_opencv` (OpenCV Zoo, 93 MB) disertakan sebagai opsional untuk dibandingkan di T-05. Semua URL dikunci ke tag/commit; lisensi upstream semua Apache-2.0 (ekspor ONNX MobileSAM: MIT). `setup.ps1` kini ikut mengunduh model (`-SkipModels` untuk melewati); `dev.ps1` memberi peringatan bila model belum valid.

## T-05: Spike performa jalur kritis (K1)
- Status: review
- User story: US-05 (target K1)
- Kriteria penerimaan:
  - [x] Skrip `vision/qa/spike_k1.py` mengukur OCR (det ≤ 960 px + rec) dan LaMa (2 potongan 512) pada 5 gambar 1080p, 10 kali, median & p90
  - [x] Dijalankan di mesin acuan (spesifikasi dicatat — menjawab PRD Q2) untuk provider CPU, dan DirectML bila ada
  - [x] Pemakaian RAM puncak dicatat (target ≤ 3 GB)
  - [x] Keputusan tertulis: anggaran waktu ARSITEKTUR §4.1 bertahan atau perlu penyesuaian
- Catatan teknis: uji `intra_op_num_threads`, `graph_optimization_level`, warm-up.
- Hasil: `docs/spikes/T-05.md`. CPU median 8,54 dtk / p90 9,13 dtk (LaMa 8,1 dtk), RAM puncak 1,2 GB; DirectML gagal
  untuk LaMa. Keputusan (disetujui 11 Des 2026): hapus dua tahap — hasil cepat OpenCV (K1 < 5 dtk) lalu LaMa di
  latar (K1b < 12 dtk). PRD & ARSITEKTUR naik ke v0.3.

## T-06: Spike render teks (uharfbuzz + skia-python) di Windows
- Status: review
- User story: US-09
- Kriteria penerimaan:
  - [x] Wheel `uharfbuzz` & `skia-python` terpasang via uv di Windows Python 3.12 (dan Linux CI)
  - [x] Prototipe merender "SAAT KAMU ÉNÄK" dengan Anton: kerning aktif, stroke 6 px join bulat, bayangan, anti-alias; dibandingkan dengan Pillow
  - [x] Keputusan tertulis: skia dipakai atau fallback Pillow (bila fallback, perbarui ARSITEKTUR D4)
- Hasil: `docs/spikes/T-06.md`. skia + HarfBuzz dipakai (D4 bertahan): kerning GPOS aktif (Pillow di Windows tanpa raqm
  tidak ber-kerning), posisi subpiksel, akses path glyph, 19,9 ms vs 23,2 ms. Linux butuh `libegl1 libgl1` (CI diperbarui).

---

## Tahap 2 — Inti data & sesi

## T-07: Skema database, model, penyimpanan berkas, kebijakan
- Status: review
- User story: fondasi US-02, US-13, US-18
- Kriteria penerimaan:
  - [x] Migrasi semua tabel ARSITEKTUR §5 (index & FK cascade sesuai), model Eloquent dengan ULID, factory
  - [x] `ProjectStorage`: path `projects/<ulid>/<asset-ulid>.<ext>` di disk privat; tulis/baca/hapus; tidak pernah menerima path dari pengguna
  - [x] `ProjectPolicy` terdaftar dan dipakai di semua route proyek (sementara selalu izin)
  - [x] Validator dokumen editor `schemaVersion: 1` (batas jumlah lapisan, panjang teks ≤ 500, rentang angka, asset milik proyek, aturan label minimum) + test unit
  - [x] Tipe TS `types/document.ts` sejajar dengan validator (test kontrak dari contoh JSON bersama)
- Catatan: belum ada route proyek; test `ProjectPolicyTest` menggagalkan CI bila kelak ada route `{project}` tanpa
  middleware `can:<aksi>,project`. Penyesuaian skema dicatat di ARSITEKTUR §5 (v0.3+).

## T-08: Halaman ketentuan & persetujuan awal
- Status: review
- User story: US-01
- Kriteria penerimaan:
  - [x] `/ketentuan` memuat larangan (hoaks, peniruan media/instansi/tokoh nyata untuk menipu, konten melanggar hukum), penjelasan label & metadata, dan bagian privasi singkat (apa disimpan, 24 jam, pengiriman lewat 9router ke penyedia AI hanya atas izin)
  - [x] Middleware `EnsureTermsAccepted` mengalihkan semua halaman/API (kecuali pengecualian §6) bila belum setuju atau versi naik
  - [x] `POST /api/v1/terms/accept` menyimpan versi & waktu di `app_settings`
  - [x] Test feature: belum setuju → redirect/403; setuju → akses; naik versi → diminta ulang
  - [x] Tampil baik di 360 px; dialog/form dapat dioperasikan papan ketik
- Catatan: isi ketentuan di `lang/id/terms.php`; versi hanya di `config/menimpa.php` dan dijaga sidik jari isi
  (test gagal bila isi berubah tanpa naik versi). Format galat API `{error:{code,message}}` dipasang global untuk
  `/api/*`. 360 px dicek dengan tangkapan layar Edge headless (iframe 360 px); papan ketik diuji lewat Vitest
  (kontrol native, fokus ke kotak centang saat galat), belum diuji manual dengan pembaca layar.

## T-09: Unggah, tempel, dan normalisasi gambar
- Status: review
- User story: US-02
- Kriteria penerimaan:
  - [x] Vision `/v1/image/normalize`: dekode aman, orientasi EXIF, buang semua metadata (termasuk GPS), sRGB, tolak > 4096 px / > 16 MP / WebP animasi; test dengan fixture ber-GPS
  - [x] `POST /api/v1/projects`: Form Request (magic bytes JPG/PNG/WebP, ≤ 10 MB), panggil normalize, simpan aset `original`, set `expires_at`
  - [x] Home: pilih berkas, seret-lepas, Ctrl+V; pesan error Indonesia untuk tiap penolakan; redirect ke editor
  - [x] Test feature untuk setiap jenis penolakan; waktu unggah → editor < 2 dtk untuk 1080p (dicatat)
- Catatan: editor di `/proyek/{project}` masih halaman sementara (gambar + ukuran); editor Konva di T-12.
  `VisionClient` baru berisi `normalize`; endpoint lain & mapping galat umum menyusul di T-11. Waktu
  unggah → editor: median 1,71 dtk dengan OPcache aktif, 5,9 dtk tanpa OPcache (lihat `docs/qa/T-09-unggah.md`);
  `setup.ps1`/`dev.ps1` memperingatkan OPcache mati dan `dev.ps1` membuang `public/hot` usang.

## T-10: Retensi 24 jam, Simpan proyek, pembersihan
- Status: review
- User story: US-18
- Kriteria penerimaan:
  - [x] `last_activity_at` & `expires_at` diperbarui di setiap aksi tulis (middleware/observer)
  - [x] `php artisan menimpa:prune [--dry-run] [--all]` menghapus berkas + baris proyek kedaluwarsa yang tidak disimpan; ringkasan jumlah & ukuran
  - [x] Dijadwalkan tiap jam (`routes/console.php`) dan dijalankan saat `dev.ps1` mulai
  - [x] `POST/DELETE /projects/{p}/save` dengan `consent:true`; daftar "Proyek tersimpan" + hapus di Home; sisa waktu tampil
  - [x] Pengaturan: "Bersihkan file lama" menampilkan pratinjau (`prune-preview`) lalu konfirmasi
  - [x] Test: berkas berusia 25 jam terhapus, proyek tersimpan tidak, `--dry-run` tidak menghapus apa pun (KPI K8)
- Catatan: sumber kebenaran retensi = `last_activity_at` + `MENIMPA_RETENTION_HOURS` (`expires_at` hanya
  turunan untuk tampilan). Middleware `project.activity` di semua route ber-{project}: 404 bila kedaluwarsa
  walau belum dibersihkan, lalu memperpanjang masa simpan; dijaga test rute. `--all` = semua proyek yang tidak
  disimpan (yang tersimpan tidak pernah dihapus prune). Folder yatim (tanpa baris DB) ikut dibersihkan bila
  berkas terbarunya > 60 menit. Halaman `/pengaturan` baru berisi retensi + bersihkan file; bagian lain menyusul.
  Diuji ujung-ke-ujung dengan vision & MySQL sungguhan pada penyimpanan terpisah (lihat laporan T-10).

## T-11: Infrastruktur run, VisionClient, dan halaman status
- Status: review
- User story: fondasi US-03/05; US-23 (status)
- Kriteria penerimaan:
  - [x] `VisionClient` (token, timeout dari env, multipart, mapping error ke kode aman) + test `Http::fake`
  - [x] `POST /projects/{p}/runs`, `GET /runs/{run}`, `POST /runs/{run}/cancel`; job dasar memperbarui `status/progress/timings/error_*`
  - [x] Klien `lib/polling.ts` (400 ms → backoff 1 dtk, berhenti saat selesai/halaman ditutup) + test Vitest
  - [x] Halaman `/status`: vision, model, provider ONNX, antrean (jumlah job, gagal), `upload_max_filesize`
  - [x] Pesan progres diumumkan via `aria-live`
- Catatan: `VisionClient::call()` selalu multipart (berkas + `params` JSON), jawaban JSON atau biner +
  `X-Result`. Kode aman: `vision_unavailable`/`vision_busy`/`vision_timeout`/`vision_error` (dicoba ulang),
  `vision_auth`, `vision_bad_response`, kode penolakan 422 dari daftar izin; pesan di `lang/id/runs.php`.
  Unggah tetap hanya membedakan "ditolak" vs `vision_unavailable`. Job `ProcessRun` = satu job untuk semua jenis;
  handler per jenis (`App\Runs\RunHandler`) didaftarkan di `RunRegistry` (masih kosong: jenis tanpa handler →
  422 `run_type_unsupported`; T-13 mendaftarkan `detect`). Galat vision sementara diulang sekali di proses yang
  sama; `$tries = 1`, timeout 120 dtk → `failed()` = `run_timeout`. Semua penulisan status bersyarat
  `status = running` sehingga pembatalan tidak tertimpa hasil yang terlambat. `DB_QUEUE_RETRY_AFTER` default
  dinaikkan 90 → 180 dtk (harus > timeout job). Polling `/runs/{run}` memeriksa policy & retensi lewat proyek
  tetapi tidak memperpanjang masa simpan. Komponen `RunProgress.vue` (aria-live, progres diumumkan per 25 %,
  petunjuk antrean setelah 10 dtk menunggu) siap dipakai editor di T-13. Halaman status: vision `/health` +
  `/v1/ping` (token), model, provider, antrean database (job menunggu/dikerjakan, job tertua > 30 dtk = worker
  macet, `failed_jobs`, run 24 jam), PHP (batas unggah ≥ `max_mb`+2, OPcache), 9router hanya aktif/nonaktif
  (detail di T-29). Diuji ujung-ke-ujung dengan vision & MySQL sungguhan pada penyimpanan terpisah:
  queued → done lewat `queue:work`, batal sebelum worker, tata letak 360 & 1366 px.

---

## Tahap 3 — Editor & jalur hapus teks

## T-12: Kerangka editor, revisi, undo/redo, bandingkan
- Status: review
- User story: US-13, US-14
- Kriteria penerimaan:
  - [x] Editor: stage Konva (gambar asli + layer patch/teks/overlay/label), zoom/geser (roda, pinch, tombol), tata letak desktop & 360 px (panel → bottom sheet)
  - [x] Store Pinia dokumen; `POST /revisions` dengan `base_seq` (409 bila konflik), `history/undo|redo`; minimal 50 langkah; bertahan setelah muat ulang
  - [x] Ctrl+Z / Ctrl+Y / Ctrl+Shift+Z + tombol toolbar
  - [x] Bandingkan: slider sebelum/sesudah & tahan-untuk-asli (spasi/tombol), berfungsi dengan sentuh
  - [x] Test Pest (revisi, pemangkasan > 200, konflik) & Vitest (store, riwayat)
- Catatan: server = sumber kebenaran riwayat (`RevisionHistory`, kunci baris proyek). Semua jawaban
  revisi/undo/redo/`GET /projects/{p}` memuat `history` {seq, document, action, undo/redo {available, action,
  steps}}; 409 (`revision_conflict`, `nothing_to_undo|redo`) ikut membawa `history` terbaru agar tab yang
  tertinggal langsung selaras. `action` = **kunci** aksi (`^[a-z][a-z0-9_.]{0,59}$`), teksnya di
  `lang/id/editor.php` `actions` (revisi awal = `create`). Batas 200 revisi di `config('menimpa.history')`.
  Store `editorDocument` menampilkan perubahan secara optimistis dan mengantrekan semua permintaan berurutan;
  galat selain 409 mengembalikan dokumen ke versi tersimpan. Belum ada alat edit di UI (dimulai T-13/T-26),
  jadi riwayat diuji lewat API + UI. Pratinjau teks/label di kanvas masih sederhana (render akurat di tahap 4,
  label final di T-25/T-26). Padanan non-seret: tombol & input zoom, panah/+/−/0/1 saat kanvas fokus, input
  angka pusat tampilan, slider bandingkan + input angka. Halaman Inertia kini dimuat per halaman sehingga Konva
  (± 230 KB) hanya diunduh di editor. Diuji di Edge sungguhan (playwright-core sementara, storage terpisah):
  riwayat bertahan setelah muat ulang, pintasan, roda/seret/panah, pinch dua jari, tahan spasi, 360 px tanpa
  geser horizontal dengan toolbar satu baris.

## T-13: Deteksi teks otomatis
- Status: review
- User story: US-03
- Kriteria penerimaan:
  - [x] Vision `/v1/detect` (RapidOCR): baris + kata, poligon 4 titik, teks, skor; test pada gambar sintetis
  - [x] `DetectTextJob` menyimpan `text_regions`; deteksi otomatis setelah unggah (bisa dimatikan di pengaturan)
  - [x] Kanvas menampilkan poligon; sakelar Baris/Kata; pilih dengan klik, Shift/Ctrl+klik, dan daftar panel samping (dapat dioperasikan papan ketik)
  - [x] Tanpa teks → pesan + ajakan "Tambah area teks"
  - [x] Waktu deteksi dicatat di `timings`
- Catatan: OCR memakai model RapidOCR (PP-OCRv5 det + rec Latin) langsung lewat ONNX Runtime seperti spike
  T-05, tanpa paket `rapidocr` (`vision/menimpa_vision/core/ocr.py`); sesi dimuat malas lewat `ModelRegistry`
  dan dibatasi `VISION_MAX_CONCURRENCY` (`runtime/limiter.py`). "DetectTextJob" = handler run
  `App\Runs\Handlers\DetectText` yang dijalankan `ProcessRun` (pola T-11). Kotak kata diturunkan dari posisi
  karakter CTC; deteksi palsu (simbol tunggal/skor < 0,5) dibuang. Endpoint baru: `POST /projects/{p}/detect`
  (tidak menggandakan run yang masih berjalan), `GET /projects/{p}/regions`, `PATCH /settings`
  (`auto_detect`). Pilihan area = status UI di store `regions`, bukan revisi. Tombol "Tambah area teks"
  tampil tetapi nonaktif sampai T-14. Spasi pada kotak centang/radio tidak lagi memicu "tahan untuk lihat
  asli". Diuji di Edge sungguhan (vision + antrean asli, storage terpisah): gambar 1600×900 dua baris →
  deteksi ±0,7 dtk (det ±0,2, rec ±0,14 dtk), ±3,6 dtk dari pilih berkas sampai daftar tampil; klik,
  Shift+klik, Esc, Baris/Kata, Spasi/Tab di daftar, gambar tanpa teks, pengaturan otomatis mati → tombol
  "Deteksi teks", dan 360 px tanpa geser horizontal.

## T-14: Area teks manual, gabung & pisah
- Status: review
- User story: US-04, US-03
- Kriteria penerimaan:
  - [x] Alat gambar kotak → 4 titik dapat diseret; padanan input angka untuk tiap titik
  - [x] `POST/PATCH/DELETE regions`, `regions/merge` (blok), pisah kembali
  - [x] Isi teks lama dapat diketik manual
  - [x] Test feature validasi poligon (di dalam batas gambar, 4 titik)
- Catatan: validasi poligon (`ValidatesPolygon` + `App\Support\Geometry\Quad`): tepat 4 titik numerik,
  di dalam gambar (tepi boleh), luas ≥ 16 px², sisi tidak bersilangan. Pisah = `POST regions/{r}/split`.
  Poligon blok = persegi berotasi terkecil (convex hull + rotating calipers) yang memuat semua anggota;
  teksnya gabungan teks anggota per baris. Menggabung blok dengan area lain meratakan anggotanya ke blok baru.
  Mengubah titik baris OCR membuang kata-katanya (posisi tidak lagi cocok); titik kata tidak bisa diubah.
  Deteksi ulang membubarkan blok yang memuat baris OCR dan melepas area manual di dalamnya. Perubahan area
  tidak masuk undo/redo (tabel `text_regions` = fakta tentang gambar asli; editan ada di revisi). Padanan
  non-seret: "Tambah di tengah" (kotak 30 % × 10 % di tengah tampilan) dan 8 input angka titik sudut.
  Di layar sempit, mode gambar menutup lembar panel. Diuji di Edge sungguhan: gambar kotak, seret pegangan,
  input angka, teks lama, poligon bersilangan ditolak (draf kembali), gabung → Kata → pisah, hapus, muat
  ulang, dan 360 px tanpa geser horizontal.

## T-15: Masker presisi per huruf
- Status: review
- User story: US-05
- Kriteria penerimaan:
  - [x] Vision `/v1/mask/text`: klaster isi, outline (cincin), bayangan/glow, dilasi yang dapat diatur; fallback kotak + `low_confidence`
  - [x] Test pada gambar sintetis berkunci (teks putih outline hitam, teks berbayangan, teks polos): IoU masker ≥ 0,85 terhadap kunci
  - [x] Lapisan masker merah semi-transparan dapat ditampilkan/disembunyikan (warna masker dapat diganti — tidak hanya mengandalkan warna)
  - [x] Pengaturan "pelebaran masker" (px)
- Catatan: kunci test = piksel yang tertutup lapisan teks ≥ 25 % (bekas yang masih terlihat). IoU terukur
  0,98–0,998 (bergaris, berbayangan, polos terang/gelap, bergaris + bayangan, miring 12°; satu kata di tengah
  baris ≥ 0,85). Latar gradien
  ditangani dengan memasang permukaan latar kuadratik dari pita di luar poligon; baris lain dikirim sebagai `avoid`
  agar huruf tetangga tidak dianggap latar. JPEG membuat masker lebih tebal (halo artefak ikut tertutup — memang
  perlu dihapus). Pratinjau = run `mask` (antrean) → asset `mask` (3 terbaru per proyek); run `erase` T-16 akan
  memakai pembuat masker yang sama. Editor: panel "Masker teks" (tampilkan, pelebaran 0–32 px tersimpan di
  pengaturan, 5 warna, gaya "Arsir dengan garis tepi" agar terbaca tanpa warna); area yang jatuh ke kotak
  disebutkan namanya. Diuji di Edge sungguhan (DB SQLite + storage di %TEMP%): 2 baris & 1 kata, warna/arsir,
  pelebaran 3 → 12 px (piksel 110 rb → 164 rb), muat ulang menyimpan pengaturan, sembunyikan, 360 px tanpa geser
  horizontal. `mask_ms` 0,27–0,35 dtk untuk 2 baris 1600×900, 0,06 dtk untuk satu kata; ±1 dtk saat CPU sibuk
  (laptop memakai baterai).

## T-16: Inpainting (LaMa, cepat, warna rata)
- Status: review
- User story: US-05
- Kriteria penerimaan:
  - [x] Vision `/v1/inpaint` metode `lama|cv_telea|cv_ns|flat`; potongan konteks + komposit hanya di masker; area berdekatan digabung
  - [x] Strategi potongan LaMa untuk pita teks lebar dipilih dengan bukti (ubin 512 skala asli vs. resize ke 512; ekspor ukuran dinamis bila K1b gagal), dicatat di PR
  - [x] Metode **Otomatis**: `EraseRegionsJob` menyimpan hasil cepat (`cv_ns`) lalu men-dispatch `RefineInpaintJob` (antrean `refine`); patch LaMa hanya menggantikan bila area belum diubah, selain itu run `superseded` (test)
  - [x] `dev.ps1` menjalankan worker kedua `queue:work --queue=refine`; `VISION_MAX_CONCURRENCY` ≥ 2
  - [x] Test: selisih piksel = 0 di luar masker (yang sudah di-feather)
  - [x] `EraseRegionsJob` (+ `/v1/pipeline/detect-and-mask` untuk "Hapus semua teks"); patch tersimpan sebagai aset & revisi baru
  - [x] Pilihan metode per area di UI (Otomatis / Cepat saja / Warna rata) + indikator "sedang dihaluskan…"
  - [x] **K1 (hasil pertama, median < 5 dtk) dan K1b (hasil LaMa, median < 12 dtk) diukur** di mesin acuan dan dicatat di PR; bila gagal, laporkan dengan angka
- Catatan: bukti lengkap di `docs/spikes/T-16.md`. Strategi LaMa = **persegi** (konteks persegi, diperkecil
  seragam ke 512) dengan penggabungan potongan yang hampir sama: pita atas & bawah meme = 1 panggilan LaMa.
  Median 5 gambar: MAE 4,93 / 4,35 dtk (resize 5,11 / 8,17 dtk; ubin 3,85 / 29,2 dtk; `cv_ns` 5,05 / 0,44 dtk).
  K1 median 4,10 dtk (maks 4,88), K1b median 9,10 dtk (maks 9,90) end-to-end di Edge. Run `erase` (antrean
  `default`, `App\Runs\Handlers\EraseRegions`) & `refine` (antrean `refine`, `RefineInpaint`); area dianggap
  berubah bila patch cepat sudah tidak ada di revisi aktif (undo/dibuang) atau tertimpa patch lain sesudahnya;
  pemeriksaan dilakukan sebelum LaMa dan lagi di dalam transaksi penyimpanan. Warna rata: warna latar otomatis
  (median cincin) atau warna pilihan. Perbaikan masker T-15 di latar ramai ikut di sini (lihat spike §4).
  Pester 5/PSScriptAnalyzer tidak terpasang di mesin pengembang (Pester 3.4): skrip diparse & fungsi baru dicek
  manual; Pester dijalankan CI.

## T-17: Kuas masker: tambah, kurangi, pulihkan
- Status: review
- User story: US-06
- Kriteria penerimaan:
  - [x] Kuas Tambah/Kurangi dengan ukuran (slider + input angka); mouse, pena, sentuh
  - [x] Masker kuas diunggah (`POST masks`) dan "Hapus ulang" hanya memproses area yang berubah
  - [x] Kuas Pulihkan mengembalikan piksel asli (sebagai lapisan dokumen, dapat di-undo)
  - [x] Setiap sapuan = satu langkah undo
- Catatan: dokumen mendapat kunci opsional `mask {assetId, appliedAssetId}`: masker hapus yang disunting kuas dan
  masker yang sudah diterapkan patch (null = gabungan masker patch, untuk dokumen T-16). Tiap sapuan Tambah/Kurangi
  mengunggah masker utuh lalu menyimpan revisi `mask.add`/`mask.subtract`; Pulihkan mengunggah potongan sapuan dan
  menambah entri `patches` bersumber `restore` (kanvas menampilkan gambar asli di bawah masker itu). "Hapus ulang"
  = run `erase_mask`: vision membandingkan masker baru dengan yang sudah diterapkan, hanya mengisi kelompok huruf
  dalam 8 px dari piksel yang berubah, dan mengembalikan masker pulihkan untuk piksel yang dikeluarkan; Otomatis
  lalu memicu `refine` (LaMa) untuk kelompok yang sama. Hapus teks biasa ikut memperbarui `mask` bila sudah ada
  (vision `/v1/mask/union`). Padanan tanpa seret: "Sapu kotak dengan angka". Diuji di Edge sungguhan (stack di
  %TEMP%, port 8012/8112): Kurangi mengembalikan "HAPUS" sementara sisa baris tetap terhapus, Tambah dengan satu
  ketukan, Hapus ulang (1 area dipulihkan + 2 tambalan; server 0,5 dtk), Pulihkan + urungkan, kotak angka +
  Otomatis → LaMa, sentuh (ketuk & seret satu jari di 360 px), 360 px tanpa geser horizontal, tanpa galat konsol.
  Ditemukan & diperbaiki: `editorDocument.commit` gagal (DataCloneError) bila dokumen masih objek props Inertia
  yang reaktif — bug laten sejak T-12, kini `toRaw` sebelum `structuredClone` (+ test).

## T-18: Set uji kualitas & skrip benchmark
- Status: review
- User story: US-24
- Kriteria penerimaan:
  - [x] `qa-set/manifest.json`: ±30 gambar, 8 kategori PRD, sumber & lisensi tiap gambar; hanya yang berlisensi jelas di-commit (sisanya disebut di manifest sebagai "lokal saja")
  - [x] Termasuk subset sintetis berkunci (latar asli diketahui)
  - [x] `vision/qa/run_benchmark.py` menjalankan pipeline (detect → mask → inpaint, kelak render), menyimpan hasil & waktu, menghasilkan `docs/qa/<versi>.md` berisi tabel rubrik kosong 1–5 (3 aspek) + K1/K5
  - [x] Benchmark pertama (`docs/qa/0.1.0-pre.md`) dijalankan untuk tahap hapus teks
- Catatan teknis: gambar dibuat sendiri atau CC0/CC-BY; jangan commit templat meme berhak cipta yang tidak jelas.
- Catatan: 31 gambar sintetis (4 per kategori, wajah 3) dibuat deterministik oleh `vision/qa/make_qa_set.py`
  (CC0, font OFL/Apache diunduh dengan SHA-256 terpatok, tidak di-commit) dan **semuanya berkunci**
  (`*.clean.png` latar asli + `*.text.png` masker teks sebenarnya); gambar tidak di-commit melainkan dibuat ulang,
  SHA-256 tercatat di manifest (`--check`). 4 entri `local` (foto & wajah asli) = "lokal saja" di
  `qa-set/local/` (di-.gitignore). Benchmark memakai kode inti vision tanpa HTTP: waktu per tahap (median dari
  `--reps`), K1/K1b, K5 (liputan poligon ≥ 50 % atau kemiripan teks), liputan masker, MAE & sisa teks terhadap
  latar asli; hasil gambar `lembar.jpg` per area di `vision/qa/results/<versi>/` untuk menilai rubrik.
  Hasil 0.1.0-pre (mesin acuan, 3 ulangan): K1 median 1,29 dtk (p90 1,98), K1b median 7,73 dtk, K5 100 %
  (45/45). **Temuan:** garis tepi hitam teks putih tidak ikut masker di latar gelap (`miring-25`, `jpeg-q25`,
  `tepi-bayangan`) sehingga tersisa huruf hitam: perlu tugas perbaikan masker (T-15) terpisah.

---

## Tahap 4 — Gaya & render teks

## T-19: Pustaka font & lisensi
- Status: review
- User story: US-22
- Kriteria penerimaan:
  - [x] ±200 font OFL/Apache/UFL di `fonts/files`, lisensi di `fonts/licenses`, `manifest.json` (id, family, style, weight, kategori, lisensi, sumber, `alias_of`)
  - [x] Tabel padanan font populer (Impact, Arial/Helvetica, Times, Comic Sans, Courier, Georgia, Futura, Verdana, Bebas) sesuai PRD US-22
  - [x] `LICENSES.md` dihasilkan dari manifest; test CI gagal bila ada font tanpa lisensi/entri atau lisensi di luar daftar izin
  - [x] `menimpa:fonts-sync` (idempoten) + `GET /fonts`, `GET /fonts/{id}/file` (cache panjang)
  - [x] Pemilih font di UI: cari & filter kategori; pratinjau memakai `FontFace`
- Catatan: 219 berkas font dari 121 keluarga (54,3 MB; OFL 192, Apache 18, UFL 9; sans 85, display 43, serif 37,
  mono 27, tulisan tangan 27), semuanya dari google/fonts commit `cee74d7` (dipatok di `fonts/sources.json`).
  Font teks biasa dapat Regular/Italic/Bold/Bold Italic; font display umumnya Regular saja. Font variabel = satu
  berkas per gaya dengan sumbu `wght` (weight 400, rentang di `axes`). Padanan: Impact → Anton/Oswald/League
  Gothic, Arial/Helvetica → Arimo/Inter, Times → Tinos, Comic Sans MS → Comic Neue/Comic Relief, Courier → Cousine/
  Courier Prime, Georgia → Gelasio, Futura → Jost, Bebas → Bebas Neue. **Penyimpangan:** Verdana dipadani
  Noto Sans & PT Sans, bukan DejaVu Sans, karena lisensi Bitstream Vera tidak ada di daftar izin. Pemeriksa CI:
  `vision/tests/test_font_library.py` (berkas, sha256, lisensi di daftar izin, teks lisensi, berkas yatim, glyph
  Latin dasar, `LICENSES.md` = hasil render manifest). Halaman `/font` (tautan "Pustaka font" di footer) memakai
  komponen `FontPicker` yang siap dipakai ulang di T-21/T-22; listbox ARIA dengan panah/Home/End, pratinjau dimuat
  malas saat terlihat. Diperiksa manual (storage & SQLite terisolasi): 219 font, `FontFace` termuat, header
  `immutable`, lebar 360 px tanpa geser horizontal.

## T-20: Estimasi gaya teks
- Status: review
- User story: US-08
- Kriteria penerimaan:
  - [x] Vision `/v1/style/estimate`: warna isi, outline (warna, tebal), bayangan (warna, offset, blur), tinggi huruf, tracking, line-height, rotasi, quad perspektif, perataan, kapitalisasi
  - [x] Test sintetis: warna ΔE < 5, tebal outline ±1 px, rotasi ±2°, perataan benar
  - [x] Hasil mengisi lapisan teks baru di dokumen saat area dipilih untuk ditimpa
- Catatan: `core/style_estimate.py` memakai analisis potongan yang sama dengan masker (`analyze_region`): isi =
  median piksel isi yang dierosi; outline = cincin yang menutup keempat sisi huruf, tebal dari ketebalan
  sub-piksel berbobot alfa, ditolak bila tampak seperti anti-alias atau glow (soliditas < 0,85); bayangan =
  sisa piksel non-isi (≥ 4 %, kontras ≥ 25 ΔE terhadap latar), offset dari korelasi silang FFT, blur dari
  pencocokan Gaussian per lapis jarak (`blur` = shadowBlur kanvas ≈ 2σ). Rotasi = sudut poligon + residu
  amplop atas/bawah (Theil–Sen); perspektif (keystone) dari gradien tepi tegak huruf; perataan dari sebaran
  tepi kiri/tengah/kanan baris dalam blok. 63 test sintetis (Anton & Tinos, JPEG, gradien, perspektif) lulus;
  ±250–450 ms per baris di mesin pengembangan. Run `style` dipicu tombol "Timpa teks" (bukan otomatis setelah
  hapus, agar hapus saja tidak membuat lapisan); lapisan baru memakai teks OCR + font bawaan
  `menimpa.default_font` (anton-regular), lapisan yang sudah ada hanya diperbarui gayanya (teks/font/tekstur
  pengguna tetap). Panel menampilkan gaya terbaca (hanya baca; penyuntingan di T-22).
  Batasan: besar keystone masih diremehkan ±40 % dan blok pendek bisa tanpa keystone; chroma JPEG 4:2:0
  menggeser warna outline tipis; ukuran font (tinggi huruf / 0,70 atau / 0,48) dan tracking kasar sampai
  T-21; bug masker outline gelap di latar gelap dari T-18 masih terbuka.

## T-21: Pencocokan font (top-5)
- Status: review
- User story: US-07
- Kriteria penerimaan:
  - [x] Vision `/v1/fonts/index` (fitur per font) & `/v1/fonts/match` (prafilter 30 → render & bandingkan → top-5 + skor + `low_confidence`)
  - [x] ≤ 2 dtk per area di mesin acuan
  - [x] Test sintetis: font yang dipakai membuat gambar ada di top-5 pada ≥ 80 % kasus set sintetis
  - [x] UI: 3–5 kandidat dengan pratinjau teks baru; peringatan "keyakinan rendah"
- Catatan: `core/font_match.py` (`api/fonts.py`) membangun indeks fitur 219 font (x-height/cap-height, rasio descender,
  rasio tebal goresan, kepadatan tinta, lebar tiap karakter ASCII, serif, italic) lewat `POST /v1/fonts/index`
  (juga dibangun malas bila belum ada saat match). `/v1/fonts/match` mengambil masker isi dari `analyze_region`,
  meluruskan sesuai sudut poligon, mem-prafilter 30 kandidat dari perkiraan rasio aspek teks + tebal goresan +
  italic, lalu merender & membandingkan dengan IoU + jarak chamfer tepi → top-5 + skor + `low_confidence`.
  `menimpa:fonts-sync` menyegarkan `/v1/fonts/index` bila vision aktif; `EstimateStyle` memanggil `/v1/fonts/match`
  untuk mengisi `font.id` (lapisan baru) dan `font.candidates`. Panel `TextLayersPanel` menampilkan daftar kandidat
  dengan `FontPreview` bergaya terdeteksi, peringatan "keyakinan rendah", dan `FontPicker` untuk memilih dari seluruh
  pustaka.

## T-22: Lapisan teks: penyuntingan & pratinjau klien
- Status: review
- User story: US-08, US-09
- Kriteria penerimaan:
  - [x] Panel atribut: input angka/pemilih warna/pipet untuk semua atribut US-08; tidak ada atribut yang hanya bisa diubah dengan seret
  - [x] Pratinjau Konva (font web, stroke, bayangan, quad) diperbarui ≤ 200 ms
  - [x] `lib/fit-text.ts` (auto-fit + pematahan baris) + test Vitest; peringatan bila tak muat pada ukuran minimum & bila glif tidak ada
  - [x] Pindah/ubah ukuran/putar di kanvas dengan Transformer + input angka
- Catatan: `lib/fit-text.ts` melakukan pematahan baris (`wrapLines`), pencarian biner ukuran font (`fitText`),
  serta deteksi glif hilang (`findMissingGlyphs`). `lib/textLayer.ts` menambah `frameToQuad` untuk konversi
  bolak-balik kotak berotasi ↔ quad 4 titik. `TextLayersPanel.vue` menyediakan sunting teks, kapitalisasi, perataan,
  warna isi/outline/bayangan (+ pipet dari gambar), ukuran/auto-fit, tracking/line-height, posisi/ukuran/rotasi,
  dan 4 titik sudut `quad` lewat pembaruan optimistis `editorDocument.commit` (pratinjau instan). `EditorCanvas.vue`
  menambah `VTransformer` (pindah/ubah ukuran/putar di kanvas) dan sampling piksel gambar asli untuk pipet.

## T-23: Render teks di server & auto-fit
- Status: review
- User story: US-09
- Kriteria penerimaan:
  - [x] Vision `/v1/render/text` (pilihan dari T-06): shaping, stroke, bayangan, warp perspektif, auto-fit (logika sama dengan klien; test kontrak dengan kasus bersama)
  - [x] `POST /render-preview` dengan debounce 600 ms; hasil menggantikan pratinjau
  - [x] Test: diakritik, banyak baris, perataan kiri/tengah/kanan, teks tak muat
- Catatan: `core/text_render.py` (`api/render.py`) merender teks memakai `uharfbuzz` + `skia-python`, stroke
  (`kRound_Join`/`kRound_Cap`), bayangan (`MaskFilter` blur), perataan kiri/tengah/kanan, serta warp perspektif ke
  kotak pembatas `quad`. Logika `wrap_lines` & `fit_text` (pencarian biner) dicerminkan ke `lib/fit-text.ts` dan
  dijaga test kontrak bersama `tests/fixtures/fit_text_contract.json`. Laravel `POST /api/v1/projects/{p}/render-preview`
  (`RenderPreviewController`) menyimpan PNG ke `AssetKind::Render`; `useTextStyle` mendebounce 600 ms lalu mengganti
  `renderAssetId` di kanvas Konva tanpa menambah langkah undo.

## T-24: Penyamaan tekstur
- Status: review
- User story: US-10
- Kriteria penerimaan:
  - [x] Estimasi noise (MAD high-pass), blur (Laplacian), kualitas JPEG (tabel kuantisasi / energi blok)
  - [x] Diterapkan pada lapisan teks & area inpaint; sakelar default aktif + kekuatan 0–100 %
  - [x] Test sintetis: estimasi sigma noise ±20 %, kualitas JPEG ±10
  - [x] Pratinjau sebelum/sesudah penyamaan tekstur
- Catatan: `core/texture.py` mengestimasi `noise_sigma` (MAD high-pass Immerkær per kanal RGB), `blur_sigma`
  (varians Laplacian), dan `jpeg_quality` (tabel kuantisasi JPEG atau energi batas blok 8×8), lalu menerapkan
  blur Gaussian → noise Gaussian → siklus encode/decode JPEG sesuai `strength` (`apply_texture`). Diterapkan di
  `/v1/render/text` (dipasok `RenderPreviewController` dari `original_asset_id`) serta `/v1/inpaint` (untuk metode
  non-`flat`). UI `TextLayersPanel` menyediakan sakelar "Samakan tekstur", input/slider kekuatan 0–100 %, dan
  tombol bandingkan sebelum/sesudah penyamaan tekstur (`bypassTexture` di `EditorCanvas`).

---

## Tahap 5 — Ekspor & pengaman

## T-25: Ekspor PNG/JPG + metadata + label tercetak
- Status: review
- User story: US-15, US-16, US-17 (render)
- Kriteria penerimaan:
  - [x] Vision `/v1/export` merender semua lapisan dari parameter, membakar label bila aktif, menyematkan metadata ARSITEKTUR §4.4
  - [x] `ExportJob` + unduhan `menimpa-<tanggal>-<id>.png|jpg`; kualitas JPG 60–100 (default 90), skala
  - [x] Test pytest membaca ulang metadata dengan pembaca independen (exiftool di CI bila tersedia, Pillow/piexif sebagai cadangan); gagal bila metadata hilang; tidak ada path/GPS/nama pengguna (KPI K7)
  - [x] Label aktif default di proyek baru dan muncul pada piksel ekspor (test)

## T-26: Label "Editan / Parodi": pengaturan & konfirmasi nonaktif
- Status: review
- User story: US-17
- Kriteria penerimaan:
  - [x] Pindah (seret + pilihan pojok + input angka), ukuran (min. 1,5 % tinggi & ≥ 10 px), opasitas (min. 30 %)
  - [x] Nonaktif hanya lewat `POST /label/disable` dengan centang pernyataan + tombol di dialog aksesibel; per proyek; simpan dokumen biasa dengan `enabled:false` ditolak (test)
  - [x] Status label tercatat di metadata ekspor
  - [x] Pilihan teks label dari daftar tetap (menunggu jawaban PRD Q6; default "Editan / Parodi")

---

## Tahap 6 — Ganti visual

## T-27: Pilih objek dengan klik (MobileSAM)
- Status: review
- User story: US-11
- Kriteria penerimaan:
  - [x] Vision `/v1/segment/embed` (cache LRU 2 + kembalikan `.npy`) & `/v1/segment/predict` (titik +/-, kotak)
  - [x] Laravel menyimpan embedding sebagai aset dan mengirim ulang bila cache vision kosong (test)
  - [x] Embedding ≤ 3 dtk, prediksi ≤ 1,5 dtk di mesin acuan (dicatat)
  - [x] Masker objek dapat dirapikan dengan kuas (T-17) dan dihapus (`erase_mask`)
- Catatan: diukur pada gambar 1080p (5 ulangan, CPU): `embed_ms` median 747,6 ms (maks 796,3 ms), `predict_ms` median 92,1 ms (maks 97,6 ms).

## T-28: Tempel gambar pengganti
- Status: todo
- User story: US-12
- Kriteria penerimaan:
  - [ ] Unggah/tempel gambar pengganti (aturan US-02), opsi potong latar dengan SAM
  - [ ] Posisi, skala, rotasi, flip, feather, opasitas — gagang kanvas + input angka
  - [ ] "Samakan warna" (transfer mean/std Lab) & "Samakan tekstur"
  - [ ] Overlay ikut dirender di ekspor (test)

---

## Tahap 7 — 9router (opsional)

## T-29: Dasar 9router: klien, ketersediaan, persetujuan, batas panggilan
- Status: todo
- User story: US-19, US-20, US-21 (fondasi)
- Kriteria penerimaan:
  - [ ] `NineRouterClient` ke `NINEROUTER_BASE_URL` dengan `Authorization: Bearer` (key dari dasbor 9router); timeout per fitur, retry 1× untuk 5xx/koneksi; mapping galat (9router tidak menyala, 401/403, 429/kuota habis, 5xx, model tidak ada) ke pesan Indonesia
  - [ ] `NineRouterStatus`: aktif bila `NINEROUTER_ENABLED`, key terisi, `GET /v1/models` menjawab ≤ 2 dtk (cache 30 dtk), dan model fitur ada di daftar; UI hanya menerima boolean per fitur
  - [ ] `EnsureNineRouterAvailable` (404 nonaktif, 503 `ai_unavailable` bila 9router mati), persetujuan per fitur (403 `consent_required`); dialog persetujuan menyebut data diteruskan 9router ke penyedia AI
  - [ ] `UsageGuard` (`NINEROUTER_DAILY_CALL_LIMIT` per fitur per hari) & `ai_usage` tanpa isi prompt/gambar
  - [ ] `dev.ps1` memberi peringatan bila `NINEROUTER_ENABLED=true` tetapi 9router tidak menjawab (tidak menyalakan/menghentikan 9router)
  - [ ] Test: key tidak muncul di props Inertia, respons, maupun log; `NINEROUTER_ENABLED=false` **atau 9router mati** → semua tombol AI tersembunyi & seluruh test alur lokal tetap lulus (KPI K9)
  - [ ] Halaman status: 9router aktif/menjawab, model per fitur ada/tidak, sisa jatah panggilan hari ini
- Catatan teknis: hanya endpoint standar OpenAI (`/v1/models`, `/v1/chat/completions`, `/v1/images/generations`). README menjelaskan cara memasang 9router, menyambungkan penyedia lewat OAuth, membuat API key, dan mengingatkan untuk membaca ketentuan penyedia.

## T-30: Urutkan kandidat font dengan AI & "Ide timpaan"
- Status: todo
- User story: US-19, US-20
- Kriteria penerimaan:
  - [ ] `ai_rank`: kirim potongan area + pratinjau top-5 lewat `/v1/chat/completions` (konten gambar) ke `NINEROUTER_MODEL_VISION`; urutan AI ditandai `rankSource: ai`, urutan lokal tetap tersimpan; gagal → tetap lokal + pesan non-blokir
  - [ ] `ai_ideas`: 3–5 saran (Indonesia/Inggris) dari `NINEROUTER_MODEL_LLM`, dapat diklik; prompt sistem melarang hoaks/peniruan/konten melanggar hukum
  - [ ] Hanya potongan area dikirim kecuali opsi "sertakan konteks gambar" dicentang
  - [ ] Test dengan `Http::fake` untuk sukses, timeout, 429/kuota habis, 9router mati, respons tak valid

## T-31: "Perbaiki dengan AI" (gambar + masker lewat 9router)
- Status: todo
- User story: US-21
- Kriteria penerimaan:
  - [ ] **Spike awal:** uji model penyedia OAuth di 9router yang bisa mengeluarkan gambar dari gambar + masker, lewat `/v1/chat/completions` dan/atau `/v1/images/generations`; hasil & pilihan dicatat di `docs/spikes/T-31.md` (menjawab PRD Q4). Bila tidak ada, fitur disembunyikan dengan alasan di Status dan sisa kriteria dicatat "tidak berlaku"
  - [ ] Dialog konfirmasi (model, penyedia, ukuran potongan, "Rp0 dari Menimpa — memakai kuota langganan", sisa jatah hari ini) → `preflight_token` 10 menit → `ai/fix`; tanpa token valid ditolak (test)
  - [ ] Hasil di-resize & dikomposit **hanya di masker**, disimpan sebagai varian; terima/tolak (dapat di-undo)
  - [ ] Timeout 90 dtk, galat ditangani; jatah harian habis → tombol nonaktif dengan penjelasan

---

## Tahap 8 — QA & polish

## T-32: E2E, aksesibilitas, dan tampilan 360 px
- Status: todo
- User story: semua (verifikasi lintas fitur)
- Kriteria penerimaan:
  - [ ] Stub vision FastAPI untuk E2E; Playwright alur unggah → deteksi → hapus → ketik → ekspor, di viewport 1366 dan 360
  - [ ] E2E dialog label, ketentuan, simpan proyek, undo/redo
  - [ ] `@axe-core/playwright` tanpa pelanggaran serius/kritis; fokus terlihat; target sentuh ≥ 24 px; kontras ≥ 4,5:1
  - [ ] Lighthouse lokal (`local-prod`): LCP < 2,5 dtk, CLS < 0,1 di halaman editor; INP dicatat
  - [ ] CI job `e2e`

## T-33: Penyetelan performa, dokumentasi, dan persiapan rilis 0.1.0
- Status: todo
- User story: KPI K1–K9
- Kriteria penerimaan:
  - [ ] Benchmark penuh `docs/qa/0.1.0.md` dengan rubrik terisi (K2–K6) dan K1/K1b di mesin acuan
  - [ ] Perbaikan performa bila K1/K1b belum tercapai (atau laporan jujur dengan angka & usulan)
  - [ ] README lengkap (instalasi Windows langkah demi langkah, unduh model, DirectML, troubleshooting port), CHANGELOG
  - [ ] Checklist Fase 6 yang relevan untuk aplikasi lokal; review dengan skill `review-standar-website`
  - [ ] Tag `v0.1.0` hanya setelah persetujuan eksplisit

---

## Pertanyaan PRD yang terkait tugas
| Pertanyaan | Dijawab paling lambat |
|---|---|
| Q1 nama pemilik | sebelum T-33 |
| Q2 mesin acuan | T-05 |
| Q3 font tambahan dari pengguna | T-19 (default: tidak, hanya font bundel) |
| Q4 model 9router (penyedia OAuth) & batas panggilan harian | T-29 / T-31 |
| Q5 ekspor WebP | T-25 (default: tidak) |
| Q6 teks label dapat diganti | T-26 (default: daftar tetap) |
