# Menimpa

Editor meme lokal untuk bersenang-senang: menimpa teks atau sebagian visual pada gambar meme agar hasilnya
menyatu dengan gambar asli. Berjalan di **Windows + Laragon** untuk **satu pengguna**, dengan model AI yang
dijalankan sendiri (ONNX, CPU).

> Status: **tahap fondasi (T-01).** Baru kerangka Laravel + Inertia + Vue; fitur editor belum ada.
> Rencana lengkap: [`docs/PRD.md`](docs/PRD.md) · [`docs/ARSITEKTUR.md`](docs/ARSITEKTUR.md) · [`docs/TASKS.md`](docs/TASKS.md)

Setiap hasil ekspor akan selalu diberi metadata "diedit dengan Menimpa" dan, secara default, label
"Editan / Parodi". Dilarang memakai Menimpa untuk hoaks atau meniru media/instansi/tokoh nyata demi menipu.

## Prasyarat

| Alat | Versi | Catatan |
|---|---|---|
| Windows | 10/11 | RAM 8–16 GB, GPU tidak wajib |
| Laragon | terbaru | menyediakan PHP & MySQL |
| PHP | ≥ 8.3 (disarankan 8.4) | ekstensi: `mbstring`, `intl`, `pdo_mysql`, `gd`, `fileinfo`, `zip` |
| Composer | 2.x | |
| MySQL | 8.0 (dari Laragon) | |
| Node.js | ≥ 22 | |
| uv | terbaru | untuk layanan vision Python 3.12 (mulai T-02) |

## Instalasi (Windows PowerShell)

Jalankan perintah satu per satu (PowerShell 5.1 tidak mendukung `&&`):

```powershell
composer install
npm ci
Copy-Item .env.example .env
php artisan key:generate
```

Nyalakan MySQL dari Laragon, buat database `menimpa` (mis. lewat HeidiSQL), lalu:

```powershell
php artisan migrate
```

> Nanti `scripts/setup.ps1` (T-03) akan mengotomatiskan langkah di atas.

## Menjalankan

Sementara `scripts/dev.ps1` belum ada (T-03), buka dua jendela PowerShell:

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

```powershell
npm run dev
```

Buka <http://127.0.0.1:8000>.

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

Test PHP lokal memakai SQLite di memori (lihat `phpunit.xml`); CI menjalankannya dengan MySQL 8.

## Konfigurasi

Semua variabel ada di [`.env.example`](.env.example) (tanpa nilai rahasia). Ringkasnya:

- `MENIMPA_*`: retensi berkas (default 24 jam), batas unggah, versi ketentuan, mode LAN (default mati).
- `VISION_*`: alamat & token layanan vision lokal (`127.0.0.1:8100`).
- `OPENROUTER_*`: fitur AI opsional. **Default `OPENROUTER_ENABLED=false`**; aplikasi tetap berfungsi penuh.
  Key hanya dibaca di server dan tidak pernah dikirim ke browser.

## Versi pustaka (dikunci di lockfile)

| Pustaka | Versi |
|---|---|
| laravel/framework | 13.46.0 |
| inertiajs/inertia-laravel | 3.8.0 |
| pestphp/pest | 4.7.8 |
| larastan/larastan | 3.16.0 |
| laravel/pint | 1.32.3 |
| vue | 3.5.47 |
| @inertiajs/vue3 | 3.11.0 |
| vite | 7.3.8 |
| tailwindcss | 4.3.5 |
| typescript | 6.0.3 |
| vue-tsc | 3.4.1 |
| eslint | 10.16.0 |
| vitest | 5.1.2 |

## Struktur

Lihat [`docs/ARSITEKTUR.md` §3](docs/ARSITEKTUR.md#3-struktur-folder). Aturan kerja proyek ada di
[`CLAUDE.md`](CLAUDE.md).
