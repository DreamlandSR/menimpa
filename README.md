# Menimpa

Editor meme lokal untuk bersenang-senang: menimpa teks atau sebagian visual pada gambar meme agar hasilnya
menyatu dengan gambar asli. Berjalan di **Windows + Laragon** untuk **satu pengguna**, dengan model AI yang
dijalankan sendiri (ONNX, CPU).

> Status: **tahap fondasi (T-01 – T-04).** Kerangka Laravel + Inertia + Vue, layanan vision, skrip lokal, dan pengunduh model; fitur editor belum ada.
> Rencana lengkap: [`docs/PRD.md`](docs/PRD.md) · [`docs/ARSITEKTUR.md`](docs/ARSITEKTUR.md) · [`docs/TASKS.md`](docs/TASKS.md)

Setiap hasil ekspor akan selalu diberi metadata "diedit dengan Menimpa" dan, secara default, label
"Editan / Parodi". Dilarang memakai Menimpa untuk hoaks atau meniru media/instansi/tokoh nyata demi menipu.

## Prasyarat

| Alat | Versi | Catatan |
|---|---|---|
| Windows | 10/11 | RAM 8–16 GB, GPU tidak wajib |
| Laragon | terbaru | menyediakan PHP & MySQL |
| PHP | ≥ 8.3 (lockfile dikunci ke platform 8.3; 8.4 juga didukung) | ekstensi: `mbstring`, `intl`, `pdo_mysql`, `gd`, `fileinfo`, `zip`, `curl`, `openssl` |
| Composer | 2.x | |
| MySQL | 8.0 (dari Laragon) | |
| Node.js | ≥ 22 | |
| uv | terbaru | untuk layanan vision Python 3.12 (mulai T-02) |

## Instalasi (Windows PowerShell)

1. Nyalakan MySQL dari Laragon (**Start All**).
2. Dari folder proyek, jalankan:

```powershell
./scripts/setup.ps1
```

Skrip ini memeriksa prasyarat (PHP >= 8.3 dan ekstensinya, `upload_max_filesize`/`post_max_size` >= 12M,
Composer, Node >= 22, uv, MySQL), memasang dependensi (Composer, npm, uv), membuat `.env` dan `vision/.env`
bila belum ada, membuat `APP_KEY` dan `VISION_TOKEN` acak yang sama di kedua berkas, membuat database
`menimpa` bila belum ada, lalu menjalankan migrasi. Aman dijalankan ulang; nilai `.env` yang sudah ada tidak ditimpa.

Setup juga mengunduh model ONNX (+- 265 MB, sekali saja) ke `vision/models/` dengan verifikasi SHA-256;
lihat [`vision/models/README.md`](vision/models/README.md) untuk sumber & lisensinya. Unduh ulang/cek kapan saja
dengan `./scripts/download-models.ps1` (opsi `-VerifyOnly`, `-IncludeOptional`, `-Only <nama>`).

Opsi: `-DirectML` (vision memakai GPU via DirectML), `-SkipInstall`, `-SkipMigrate`, `-SkipModels`.

> Bila PowerShell menolak menjalankan skrip, jalankan sekali:
> `Set-ExecutionPolicy -Scope CurrentUser RemoteSigned`

## Menjalankan

```powershell
./scripts/dev.ps1
```

Menyalakan Laravel (127.0.0.1:8000), Vite (127.0.0.1:5173), queue worker, scheduler, dan layanan vision
(127.0.0.1:8100). Sebelum menyala, skrip memeriksa port yang bentrok dan berhenti dengan nama & PID proses
yang memakainya (proses lain tidak pernah dihentikan). Log: `storage/logs/dev-*.log`. **Ctrl+C** menghentikan
semua proses yang dimulai skrip. Bila salah satu proses mati, skrip menampilkan log-nya lalu menghentikan sisanya.

Opsi: `-NoVite` (pakai hasil `npm run build`), `-DirectML`, `-UseLaragonWeb` (pakai Apache/Nginx Laragon,
bukan `php artisan serve`), `-LaravelPort <n>`.

## Perintah kualitas

| Tujuan | Perintah |
|---|---|
| Lint PHP | `vendor/bin/pint --test` (perbaiki: `vendor/bin/pint`) |
| Analisis statis PHP | `vendor/bin/phpstan analyse` |
| Lint JS/Vue | `npm run lint` (perbaiki: `npm run lint:fix`) |
| Type-check | `npm run typecheck` |
| Test PHP | `php artisan test` |
| Test JS | `npm run test` |
| Build | `npm run build` |
| Skrip PowerShell | `Invoke-ScriptAnalyzer -Path scripts -Recurse -Settings scripts/PSScriptAnalyzerSettings.psd1` · `Invoke-Pester scripts/tests` |

Test PHP lokal memakai SQLite di memori (lihat `phpunit.xml`); CI menjalankannya dengan MySQL 8.

## Konfigurasi

Semua variabel ada di [`.env.example`](.env.example) (tanpa nilai rahasia). Ringkasnya:

- `MENIMPA_*`: retensi berkas (default 24 jam), batas unggah, versi ketentuan, mode LAN (default mati).
- `VISION_*`: alamat & token layanan vision lokal (`127.0.0.1:8100`).
- `NINEROUTER_*`: fitur AI opsional lewat [9router](https://github.com/decolua/9router), proxy AI lokal yang Anda
  nyalakan sendiri (default `http://127.0.0.1:20128/v1`). **Default `NINEROUTER_ENABLED=false`**; aplikasi tetap
  berfungsi penuh. Isi API key dari dasbor 9router dan model dari penyedia yang tersambung lewat OAuth/langganan.
  Key hanya dibaca di server dan tidak pernah dikirim ke browser. Baca ketentuan layanan penyedia Anda sebelum
  memakainya lewat 9router.

## Versi pustaka (dikunci di lockfile)

| Pustaka | Versi |
|---|---|
| laravel/framework | 13.46.0 (Symfony 7.4, karena platform PHP 8.3) |
| inertiajs/inertia-laravel | 3.8.0 |
| pestphp/pest | 4.7.8 |
| larastan/larastan | 3.16.0 |
| laravel/pint | 1.32.3 |
| vue | 3.5.47 |
| @inertiajs/vue3 | 3.11.0 |
| konva | 10.14.0 |
| vue-konva | 4.0.1 |
| pinia | 4.1.0 |
| vite | 7.3.8 |
| tailwindcss | 4.3.5 |
| typescript | 6.0.3 |
| vue-tsc | 3.4.1 |
| eslint | 10.16.0 |
| vitest | 5.1.2 |

## Struktur

Lihat [`docs/ARSITEKTUR.md` §3](docs/ARSITEKTUR.md#3-struktur-folder). Aturan kerja proyek ada di
[`CLAUDE.md`](CLAUDE.md).
