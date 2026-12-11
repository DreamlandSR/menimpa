# QA T-09: waktu unggah → editor (1080p)

Tanggal: 11 Desember 2026 · Mesin acuan: i7-1065G7, RAM 16 GB, Windows 11, Laragon PHP 8.3.16 (NTS), MySQL Laragon.

## Cara mengukur

- Gambar uji: JPEG 1920×1080 sintetis (gradien + derau acak + kotak, ber-EXIF GPS), 0,89 MB. Derau acak adalah
  kasus terburuk untuk kompresi PNG; meme biasa (bidang warna datar) jauh lebih cepat dienkode.
- `php artisan serve` (127.0.0.1, port uji) + vision `uv run --directory vision python -m menimpa_vision`,
  basis data `menimpa_test`.
- Diukur dengan `curl.exe`: `POST /api/v1/projects` (multipart), lalu `GET /proyek/{id}` (halaman editor).
  1 pemanasan + 7 pengulangan. Angka server dari `timings` di respons (juga di header `Server-Timing`).

## Hasil

| Konfigurasi | unggah→editor median | rentang | normalize (Laravel→vision) |
|---|---|---|---|
| Bawaan mesin ini: OPcache **mati**, `public/hot` usang | 5,93 dtk | 5,57–6,16 | 1,0–1,2 dtk |
| OPcache aktif, tanpa `public/hot` usang (SSR Inertia mati) | **1,71 dtk** | 0,99–2,41 | 0,36–1,10 dtk |

Rincian (konfigurasi kedua): validasi ≤ 1 ms, normalize 355–1098 ms (di dalam vision ±300–800 ms; enkode
PNG 1080p berderau ±240 ms, gambar datar ±50 ms), simpan berkas + 3 baris DB 47–216 ms, halaman editor
206–686 ms.

## Temuan

1. **OPcache tidak aktif** di PHP Laragon mesin ini → setiap permintaan mengompilasi ulang semua berkas PHP
   (±1 dtk/permintaan). `setup.ps1` dan `dev.ps1` kini memperingatkan bila OPcache mati.
2. **`public/hot` usang** (Vite yang dihentikan paksa) → halaman kosong dan Inertia v3 mencoba SSR ke
   `127.0.0.1:5173` (koneksi ditolak di Windows ±2 dtk per halaman). `dev.ps1` kini menghapusnya saat mulai
   (hanya bila port Vite tidak dipakai) dan setelah menghentikan Vite. `.env.example`: `INERTIA_SSR_ENABLED=false`.
3. Variasi besar antar-pengulangan berasal dari CPU laptop (turbo/termal), bukan dari kode.

## Kesimpulan

Target < 2 dtk **terpenuhi pada median (1,71 dtk) dengan OPcache aktif**, untuk gambar kasus terburuk;
p90 (±2,4 dtk) masih di atas target. Tanpa OPcache target tidak terpenuhi. Pengujian ulang setelah OPcache
diaktifkan permanen di `php.ini` dan dengan meme nyata berlisensi jelas dicatat sebagai tindak lanjut.
