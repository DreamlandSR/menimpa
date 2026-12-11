# PRD: Menimpa — Editor Meme "Timpa Teks & Visual"
Versi: 0.3 · Tanggal: 11 Desember 2026 (0.1: 10 Des 2026, disetujui Gerbang 1) · Pemilik: [diisi pemilik produk]

> Status: **v0.3 disetujui (11 Des 2026)** — perubahan terakhir: K1 diukur sampai **hasil hapus pertama**
> (cepat), LaMa menyusul di latar (hasil spike T-05). Lihat [Riwayat perubahan](#riwayat-perubahan).
> Desain teknis rinci (struktur folder, skema DB, endpoint) akan ditulis di `docs/ARSITEKTUR.md` (Fase 2).

---

## 1. Latar belakang & tujuan

Membuat variasi meme biasanya berarti menghapus teks lama dengan kotak putih lalu mengetik teks baru
dengan font seadanya. Hasilnya tampak "tempelan". **Menimpa** adalah editor meme untuk bersenang-senang
yang menimpa teks (atau sebagian visual) pada gambar meme sehingga hasilnya **menyatu dengan gambar asli**:
latar di bekas teks dipulihkan, gaya teks baru meniru gaya teks lama, dan tekstur gambar disamakan.

Aplikasi berjalan **lokal** di satu komputer Windows (Laragon) untuk **satu pengguna**, dengan seluruh
model AI dijalankan sendiri (ONNX, CPU). Integrasi AI tambahan lewat **9router** (proxy AI yang dijalankan
pengguna di komputernya sendiri) bersifat **opsional**; aplikasi harus berfungsi penuh tanpanya.

Karena hasilnya sengaja dibuat meyakinkan, **pengaman anti-penyalahgunaan adalah bagian dari MVP**, bukan
tambahan: metadata "diedit dengan Menimpa" di setiap ekspor, label "Editan / Parodi" yang aktif secara
default, halaman ketentuan, dan retensi file yang pendek.

### Tujuan
1. Menimpa teks meme dengan hasil yang sulit dibedakan dari aslinya pada kasus umum (latar polos,
   teks bergaris tepi gaya meme klasik) dalam hitungan detik.
2. Memberi kendali manual penuh (masker, font, warna, outline, posisi) untuk kasus yang gagal otomatis.
3. Mengganti objek visual (klik → segmentasi → hapus → tempel gambar lain) dengan tepi yang menyatu.
4. Menjaga agar hasil selalu dapat dikenali sebagai editan (metadata + label default).

## 2. Ukuran keberhasilan (KPI)

Diukur pada **set uji ±30 meme** (lihat §6.6) pada mesin acuan, dicatat setiap rilis di `docs/qa/`.

| # | KPI | Target MVP | Cara ukur |
|---|-----|-----------|-----------|
| K1 | Waktu **deteksi + hasil hapus pertama** gambar 1080p (1920×1080), CPU | median **< 5 dtk**, p90 < 8 dtk | log waktu per tahap di layanan vision, mesin acuan §6.2 |
| K1b | Waktu sampai **hasil LaMa** menggantikan hasil cepat (2 area teks), CPU | median **< 12 dtk** | idem |
| K2 | Kebersihan hapus teks (rubrik 1–5) | rata-rata ≥ 4,0; tidak ada gambar bernilai 1 pada kategori "latar polos" | rubrik manual §6.6 |
| K3 | Kemiripan gaya teks baru (rubrik 1–5) | rata-rata ≥ 3,5 dengan setelan otomatis | rubrik manual |
| K4 | Kesan menyatu keseluruhan (rubrik 1–5) | rata-rata ≥ 3,5 otomatis; ≥ 4,0 setelah ≤ 2 menit koreksi manual | rubrik manual |
| K5 | Deteksi teks | ≥ 90 % baris teks pada set uji terdeteksi (sisanya bisa ditambah manual) | hitung manual vs daftar baris |
| K6 | Kandidat font | font "yang dinilai pas" ada di top-5 pada ≥ 70 % kasus | rubrik manual |
| K7 | Pengaman | 100 % ekspor memuat metadata Menimpa; label aktif default 100 % | test otomatis pada berkas ekspor |
| K8 | Retensi | 0 berkas sesi berusia > 24 jam (kecuali proyek yang disimpan) setelah pembersihan berjalan | test otomatis + `menimpa:prune --dry-run` |
| K9 | Mode lokal | 100 % alur MVP lulus dengan `NINEROUTER_ENABLED=false` atau 9router mati | test end-to-end |

## 3. Pengguna & peran

| Peran | Deskripsi | Hak akses |
|-------|-----------|-----------|
| **Pengguna lokal** (satu-satunya peran MVP) | Pemilik komputer yang membuat meme untuk hiburan | Semua fitur, semua proyek, pengaturan, pembersihan file |
| *(Nanti)* Pengguna terdaftar / admin | Bila aplikasi dipublikasikan | Di luar MVP; struktur kode disiapkan (lihat §6.8) |

Perangkat utama: **desktop Windows 10/11** (browser Chrome/Edge). Tata letak juga harus layak di
**layar 360 px** (lihat asumsi A4 tentang akses dari ponsel).

## 4. Ruang lingkup

### Termasuk (MVP)
1. **Unggah** JPG/PNG/WebP maks. 10 MB, seret-lepas, atau tempel dari clipboard.
2. **Deteksi teks otomatis** (per baris dan per kata) + **tambah area teks manual** bila deteksi gagal.
3. **Hapus teks rapi**: masker presisi per huruf (isi, outline, bayangan), inpainting, kuas tambah/kurangi
   masker, pilihan metode isi (LaMa / OpenCV cepat / warna rata), kuas "pulihkan dari asli".
4. **Pencocokan gaya**: 3–5 kandidat font dengan pratinjau teks baru; deteksi warna isi, warna & tebal
   outline, bayangan, ukuran, rotasi, kemiringan/perspektif; semua bisa diubah manual.
5. **Render teks baru**: auto-fit ke area asli, perataan sesuai asli, penyamaan tekstur (noise, blur,
   artefak JPEG).
6. **Ganti visual**: klik objek → segmentasi (MobileSAM) → hapus (inpaint) → tempel gambar lain dengan
   posisi, skala, rotasi, blending tepi (feather) dan penyesuaian warna dasar.
7. **Undo/redo**, bandingkan sebelum/sesudah, **ekspor PNG/JPG**.
8. **Pengaman**: metadata ekspor, label "Editan / Parodi" default aktif, halaman ketentuan, persetujuan
   ketentuan saat pertama kali pakai, retensi 24 jam + "Simpan proyek" atas izin.
9. **Pustaka font** ±200 font berlisensi bebas (OFL/Apache/UFL) + padanan font meme populer + berkas lisensi.
10. **9router opsional**: urutkan kandidat font & baca konteks (vision), "Ide timpaan" (LLM),
    "Perbaiki dengan AI" (gambar + masker ke model yang bisa mengeluarkan gambar) dengan konfirmasi;
    hanya memakai penyedia yang tersambung lewat **OAuth terverifikasi** (langganan) di 9router.
11. **Operasional lokal**: `scripts/dev.ps1`, skrip unduh model dengan checksum, perintah & tombol
    pembersihan file, set uji kualitas.

### Tidak termasuk
- Akun pengguna, login, galeri publik, berbagi tautan.
- Pembuatan gambar dengan AI generatif (text-to-image).
- Aplikasi mobile native.
- Aksara non-Latin (Arab/Jawi, CJK, Thai, Devanagari, dll.) dan teks kanan-ke-kiri.
- Teks melengkung/mengikuti lintasan (hanya garis lurus dengan rotasi/kemiringan/perspektif).
- Video, GIF, dan WebP animasi (hanya JPG/PNG/WebP statis).
- Peningkatan resolusi (super-resolution) dan pembersihan wajah.
- Manifest C2PA / Content Credentials bertanda tangan (dicatat sebagai pengembangan berikutnya).
- Rate limit dan multi-pengguna (hanya disiapkan strukturnya).
- Komponen Rust.

## 5. User story & kriteria penerimaan

Konvensi: setiap kriteria harus dapat diuji (otomatis atau dengan langkah manual yang tertulis).

### A. Masuk & unggah

- **US-01**: Sebagai pengguna, saya ingin membaca dan menyetujui ketentuan penggunaan saat pertama kali
  membuka Menimpa agar saya tahu batasan penggunaannya.
  - [ ] Saat pertama dibuka (belum ada persetujuan tersimpan), muncul layar ringkasan ketentuan dengan
        tautan ke halaman lengkap `/ketentuan`; editor tidak bisa dipakai sebelum dicentang & disetujui.
  - [ ] Persetujuan disimpan beserta versi ketentuan dan waktu; bila versi ketentuan naik, persetujuan diminta ulang.
  - [ ] Halaman `/ketentuan` selalu bisa diakses dari footer/menu, juga di layar 360 px.

- **US-02**: Sebagai pengguna, saya ingin mengunggah gambar dengan memilih berkas, seret-lepas, atau
  menempel dari clipboard agar cepat mulai mengedit.
  - [ ] Menerima JPG, PNG, WebP statis hingga 10 MB; jenis berkas diverifikasi dari isi (magic bytes),
        bukan hanya ekstensi.
  - [ ] Berkas > 10 MB, jenis lain, WebP animasi, atau gambar rusak ditolak dengan pesan jelas dalam bahasa Indonesia.
  - [ ] Dimensi dibatasi (usulan: sisi terpanjang ≤ 4096 px dan ≤ 16 MP); gambar lebih besar ditolak atau
        ditawarkan untuk diperkecil (keputusan final di ARSITEKTUR).
  - [ ] Ctrl+V di halaman editor/beranda menempelkan gambar dari clipboard; bila clipboard tidak berisi gambar, tampil pesan.
  - [ ] Orientasi EXIF diterapkan; metadata EXIF asli (termasuk GPS) **dibuang** dari salinan kerja.
  - [ ] Setelah unggah, sesi proyek baru terbentuk dan pengguna diarahkan ke editor dalam < 2 dtk (tanpa deteksi).

### B. Deteksi teks

- **US-03**: Sebagai pengguna, saya ingin teks di gambar terdeteksi otomatis dan ditampilkan sebagai kotak
  agar saya bisa memilih teks mana yang akan ditimpa.
  - [ ] Deteksi berjalan otomatis setelah unggah (bisa dimatikan di pengaturan) dengan indikator progres.
  - [ ] Setiap baris tampil sebagai kotak (poligon berotasi bila miring) dengan isi teks hasil OCR; kata
        dapat ditampilkan per kata dengan sakelar "Baris / Kata".
  - [ ] Pengguna dapat memilih satu atau beberapa kotak (klik, Shift/Ctrl+klik, atau daftar di panel samping).
  - [ ] Kotak dapat digabung (mis. dua baris jadi satu blok) dan dipisah kembali.
  - [ ] Bila tidak ada teks terdeteksi, tampil pesan dan ajakan menggunakan "Tambah area teks".

- **US-04**: Sebagai pengguna, saya ingin menggambar area teks secara manual agar teks yang tidak
  terdeteksi (resolusi rendah, gaya unik) tetap bisa ditimpa.
  - [ ] Alat "Tambah area teks" menggambar kotak, lalu sudut dapat diputar/dimiringkan (4 titik).
  - [ ] Area manual diproses sama seperti hasil deteksi (masker, gaya, render); isi teks lama bisa diketik
        manual bila OCR tidak terbaca.

### C. Penghapusan teks

- **US-05**: Sebagai pengguna, saya ingin teks terpilih dihapus dengan masker presisi per huruf (termasuk
  outline dan bayangan) dan latarnya dipulihkan agar bekasnya tidak terlihat.
  - [ ] Masker dibuat per huruf (bukan kotak penuh) dan mencakup isi, outline, serta bayangan jatuh/glow
        yang terdeteksi; masker dapat ditampilkan sebagai lapisan merah semi-transparan.
  - [ ] Hapus berjalan dua tahap: **hasil cepat** (OpenCV Telea/NS) tampil lebih dulu, lalu **LaMa** berjalan di
        latar dan menggantikan patch saat selesai, dengan indikator "sedang dihaluskan…". Pengguna tetap bisa
        mengedit selama LaMa berjalan; hasil LaMa masuk sebagai revisi baru (dapat di-undo ke hasil cepat).
  - [ ] Area di luar masker tidak berubah (selisih piksel = 0 di luar masker yang sudah dilebarkan/feather,
        diverifikasi test), baik untuk hasil cepat maupun LaMa.
  - [ ] Target K1 (hasil pertama) dan K1b (hasil LaMa) terpenuhi untuk gambar 1080p di mesin acuan.
  - [ ] Pengguna dapat mengatur "pelebaran masker" (dilasi, px) dan menjalankan ulang hapus.
  - [ ] Pengguna dapat memilih metode isi per area: **Otomatis** (default: cepat lalu LaMa), **Cepat saja**
        (OpenCV Telea/NS), **Warna rata** (warna latar terdeteksi/pilihan).

- **US-06**: Sebagai pengguna, saya ingin kuas manual untuk menambah atau mengurangi masker agar bisa
  memperbaiki hasil otomatis yang kurang pas.
  - [ ] Kuas Tambah, Kuas Kurangi, ukuran kuas dapat diatur (slider + input angka), bekerja dengan mouse,
        pena, dan sentuh.
  - [ ] Setelah mengubah masker, tombol "Hapus ulang" hanya memproses area yang berubah.
  - [ ] Kuas **Pulihkan** mengembalikan piksel asli pada area yang disapu (mis. wajah yang rusak oleh inpainting).
  - [ ] Setiap sapuan kuas tercatat di riwayat undo.

### D. Pencocokan gaya teks

- **US-07**: Sebagai pengguna, saya ingin aplikasi menebak font yang paling mirip dan menampilkan 3–5
  kandidat dengan pratinjau teks baru saya agar mudah memilih yang paling pas.
  - [ ] Untuk setiap area teks, tampil 3–5 kandidat font terurut skor kemiripan, masing-masing dengan
        pratinjau teks baru dalam gaya yang terdeteksi (warna, outline).
  - [ ] Pengguna dapat memilih font lain dari seluruh pustaka (cari berdasarkan nama, filter kategori:
        sans, serif, display/meme, tulisan tangan, monospace).
  - [ ] Pencocokan berjalan lokal; bila 9router aktif dan diizinkan, urutan kandidat dapat diperhalus
        oleh model vision (lihat US-19), dengan sumber urutan ditandai.
  - [ ] Waktu pencocokan font per area ≤ 2 dtk di mesin acuan (di luar target K1).

- **US-08**: Sebagai pengguna, saya ingin warna isi, warna & tebal outline, bayangan, ukuran, rotasi, dan
  kemiringan/perspektif teks asli terdeteksi otomatis, serta bisa saya ubah manual.
  - [ ] Atribut yang dideteksi: warna isi, warna outline, tebal outline (px), bayangan (warna, offset, blur),
        tinggi huruf/ukuran, spasi huruf & baris, kapitalisasi (SEMUA KAPITAL/biasa), rotasi (°),
        kemiringan/perspektif (4 titik sudut), perataan (kiri/tengah/kanan).
  - [ ] Setiap atribut punya kontrol manual berupa **input angka/pemilih warna** (bukan hanya seret),
        termasuk pipet warna dari gambar.
  - [ ] Perubahan atribut memperbarui pratinjau di kanvas ≤ 200 ms (pratinjau sisi klien), render final
        berkualitas tinggi dijalankan di server.

### E. Render teks baru

- **US-09**: Sebagai pengguna, saya ingin mengetik teks baru dan teks itu otomatis disesuaikan agar muat di
  area asli dengan perataan yang sama.
  - [ ] Auto-fit: ukuran font diperkecil/diperbesar dan baris dipatahkan agar muat di area asli; ukuran
        minimum dapat diatur; bila tidak muat pada ukuran minimum, tampil peringatan.
  - [ ] Perataan mengikuti hasil deteksi (dapat diubah); mendukung banyak baris dan `\n` manual.
  - [ ] Mendukung huruf Latin termasuk diakritik umum (é, ñ, ü, dll.) dan emoji **tidak** wajib (dicatat
        bila font tidak memiliki glif: tampil peringatan glif hilang).
  - [ ] Area teks dapat dipindah, diubah ukuran, dan diputar langsung di kanvas maupun lewat input angka.

- **US-10**: Sebagai pengguna, saya ingin teks baru memiliki tekstur yang sama dengan gambar (noise, blur
  ringan, artefak JPEG) agar tidak tampak tempelan.
  - [ ] Sistem mengestimasi tingkat noise, blur, dan kualitas JPEG di sekitar area teks dan menerapkannya
        pada lapisan teks baru.
  - [ ] Ada sakelar "Samakan tekstur" (default aktif) dan slider kekuatan 0–100 %.
  - [ ] Pratinjau "sebelum/sesudah penyamaan tekstur" dapat dibandingkan.

### F. Ganti visual

- **US-11**: Sebagai pengguna, saya ingin memilih objek dengan klik agar bagian visual tertentu bisa
  dihapus atau diganti.
  - [ ] Klik positif/negatif (titik tambah/kurang) dan kotak seleksi menghasilkan masker objek (MobileSAM)
        dalam ≤ 1,5 dtk per klik setelah embedding gambar dihitung (embedding ≤ 3 dtk, sekali per gambar).
  - [ ] Masker objek dapat diperhalus dengan kuas tambah/kurangi (sama dengan US-06).
  - [ ] Tombol "Hapus objek" mengisi area dengan inpainting.

- **US-12**: Sebagai pengguna, saya ingin menempelkan gambar lain ke area objek dengan pengaturan posisi,
  skala, rotasi, dan blending tepi agar penggantinya menyatu.
  - [ ] Gambar pengganti dapat diunggah/ditempel (aturan berkas sama dengan US-02).
  - [ ] Opsi "potong latar gambar pengganti" dengan klik (MobileSAM) sebelum ditempel.
  - [ ] Kontrol posisi, skala, rotasi, flip horizontal, feather tepi (px), opasitas; tersedia sebagai
        input angka dan gagang di kanvas.
  - [ ] Opsi "Samakan warna" (penyesuaian kecerahan/kontras/suhu warna terhadap sekitar) dan "Samakan
        tekstur" (sama dengan US-10).

### G. Riwayat, perbandingan, ekspor

- **US-13**: Sebagai pengguna, saya ingin undo/redo agar bisa bereksperimen tanpa takut.
  - [ ] Ctrl+Z / Ctrl+Y (dan Ctrl+Shift+Z) serta tombol di toolbar; minimal 50 langkah per sesi.
  - [ ] Undo mencakup: pilihan area, masker, hapus/inpaint, atribut teks, objek tempelan, label.
  - [ ] Riwayat bertahan saat halaman dimuat ulang selama sesi belum kedaluwarsa.

- **US-14**: Sebagai pengguna, saya ingin membandingkan sebelum/sesudah agar bisa menilai hasil.
  - [ ] Mode penggeser (slider) dan mode tahan-untuk-lihat-asli (tombol/tahan spasi), juga berfungsi dengan sentuh.

- **US-15**: Sebagai pengguna, saya ingin mengekspor hasil sebagai PNG atau JPG.
  - [ ] Pilihan format PNG/JPG, kualitas JPG (60–100, default 90), ukuran asli (default) atau diperkecil.
  - [ ] Ekspor dirender di server dengan resolusi penuh dan diunduh dengan nama `menimpa-<tanggal>-<id>.png|jpg`.
  - [ ] Setiap ekspor memuat metadata Menimpa (US-16) dan label sesuai pengaturan (US-17).

### H. Pengaman

- **US-16**: Sebagai pemilik produk, saya ingin setiap ekspor menyematkan metadata bahwa gambar telah diedit
  dengan Menimpa agar editan dapat dikenali.
  - [ ] JPG: XMP (`xmp:CreatorTool = "Menimpa <versi>"`, `dc:description`, `Iptc4xmpExt:DigitalSourceType =
        compositeWithTrainedAlgorithmicMedia`, `xmpMM:History` berisi aksi "edited") + EXIF `Software` dan
        `ImageDescription`.
  - [ ] PNG: chunk iTXt `XML:com.adobe.xmp` dengan isi XMP yang sama + tEXt `Software` dan `Comment`.
  - [ ] Metadata selalu ditulis, termasuk bila label dinonaktifkan; ada test otomatis yang membaca ulang
        berkas ekspor (mis. exiftool/Pillow) dan gagal bila metadata hilang.
  - [ ] Tidak ada data pribadi (nama pengguna, path lokal, GPS) di metadata.

- **US-17**: Sebagai pengguna, saya ingin label kecil "Editan / Parodi" yang bisa saya atur, dan hanya bisa
  dimatikan dengan konfirmasi eksplisit, agar hasil tetap jujur tanpa merusak komposisi.
  - [ ] Label aktif secara default di setiap proyek baru dan ikut ter-render (dibakar ke piksel) saat ekspor.
  - [ ] Label dapat dipindah (seret atau pilihan pojok), diubah ukuran (dengan batas minimum terbaca,
        usulan tinggi ≥ 1,5 % tinggi gambar dan ≥ 10 px), dan diubah opasitas (usulan minimum 30 %).
  - [ ] Menonaktifkan label membuka dialog konfirmasi yang menjelaskan risiko dan meminta tindakan
        eksplisit (mis. mencentang "Saya mengerti dan tidak akan memakai gambar ini untuk menipu" lalu
        menekan tombol); pilihan berlaku **per proyek** dan tidak tersimpan sebagai default global.
  - [ ] Status label (aktif/nonaktif) dicatat di metadata ekspor.

- **US-18**: Sebagai pengguna, saya ingin unggahan saya terhapus otomatis setelah 24 jam kecuali saya memilih
  menyimpannya, agar gambar tidak tertinggal tanpa sepengetahuan saya.
  - [ ] Semua berkas sesi (asli, masker, hasil antara, ekspor) dan baris DB terkait dihapus otomatis setelah
        **24 jam** sejak aktivitas terakhir (nilai dapat diatur di `.env`).
  - [ ] Tombol "Simpan proyek" meminta persetujuan eksplisit; proyek tersimpan tidak dihapus otomatis dan
        tampil di daftar "Proyek tersimpan" dengan tombol Hapus.
  - [ ] Pembersihan berjalan lewat scheduler Laravel (bila aktif) **dan** saat aplikasi/worker dinyalakan;
        tersedia perintah `php artisan menimpa:prune [--dry-run] [--all]` dan tombol "Bersihkan file lama"
        di halaman Pengaturan yang menampilkan jumlah & ukuran berkas sebelum dihapus.
  - [ ] Editor menampilkan sisa waktu sebelum sesi kedaluwarsa.
  - [ ] Berkas sementara di layanan vision tidak disimpan ke disk lebih lama dari durasi permintaan.

### I. Fitur AI opsional (9router)

Ketentuan umum untuk US-19 – US-21:
- Menimpa memanggil 9router di `NINEROUTER_BASE_URL` (default `http://127.0.0.1:20128/v1`, API kompatibel
  OpenAI) dengan API key yang dibuat di dasbor 9router (`Authorization: Bearer`). Hanya Laravel yang memanggil.
- 9router dinyalakan dan dikelola pengguna sendiri; Menimpa hanya **memeriksa** apakah 9router menjawab.
  Bila mati/tidak terjangkau, fitur AI disembunyikan dan semua alur lokal tetap berjalan.
- Model untuk tiap fitur diisi di `.env` dan harus berasal dari penyedia yang tersambung lewat **OAuth
  terverifikasi** (langganan) di 9router. Kemampuan (membaca gambar, mengeluarkan gambar) bergantung pada model;
  halaman Status menampilkan model yang dikonfigurasi dan apakah ada di `GET /v1/models` 9router.
- 9router meneruskan data ke penyedia di belakangnya, jadi persetujuan pengiriman ke pihak ketiga tetap wajib.

- **US-19**: Sebagai pengguna, saya ingin (bila 9router aktif) model vision membantu membaca teks/konteks
  dan mengurutkan kandidat font agar tebakan lebih tepat.
  - [ ] Hanya tampil bila `NINEROUTER_ENABLED=true`, key terisi, dan 9router menjawab; tidak pernah dipanggil
        otomatis tanpa persetujuan — pertama kali dipakai, dialog menjelaskan bahwa **potongan gambar diteruskan
        9router ke penyedia AI pihak ketiga**.
  - [ ] Yang dikirim hanya potongan area teks (bukan gambar utuh) kecuali pengguna memilih "sertakan konteks gambar".
  - [ ] Bila gagal/timeout, hasil lokal tetap dipakai dan tampil pesan non-blokir.

- **US-20**: Sebagai pengguna, saya ingin tombol "Ide timpaan" yang menyarankan teks pengganti lucu sesuai
  konteks meme.
  - [ ] Menghasilkan 3–5 saran teks (bahasa mengikuti pilihan: Indonesia/Inggris) yang dapat diklik untuk dipakai.
  - [ ] Prompt sistem melarang saran yang meniru media berita/instansi/tokoh nyata untuk menipu, hoaks,
        ujaran kebencian, atau konten melanggar hukum.
  - [ ] Bila 9router nonaktif atau tidak terjangkau, tombol disembunyikan (bukan error).

- **US-21**: Sebagai pengguna, saya ingin tombol opsional "Perbaiki dengan AI" untuk area bermasker yang
  hasil lokalnya kurang bagus, dengan konfirmasi sebelum dijalankan.
  - [ ] Dikirim ke 9router sebagai potongan gambar + masker kepada model yang bisa mengeluarkan gambar
        (lewat `/v1/chat/completions`, atau `/v1/images/generations` bila model mendukung masukan gambar);
        model yang cocok dibuktikan di awal T-31. Bila tidak ada, fitur disembunyikan dan alasannya tampil di Status.
  - [ ] Sebelum memanggil, tampil dialog berisi model, penyedia OAuth/langganan yang dipakai, ukuran area yang
        dikirim, **perkiraan biaya: Rp0 dari Menimpa — memakai kuota langganan di 9router**, sisa jatah
        panggilan hari ini, dan tombol konfirmasi.
  - [ ] Hasil AI tampil sebagai **varian** yang bisa diterima atau ditolak; piksel di luar masker tetap
        diambil dari gambar lokal (hasil AI dikomposit hanya di area masker).
  - [ ] Timeout dapat diatur (default 90 dtk untuk edit gambar, 30 dtk untuk LLM/vision); 9router mati,
        error jaringan, 401/403/429/5xx, dan kuota penyedia habis ditangani dengan pesan jelas tanpa membocorkan key.
  - [ ] Batas jumlah panggilan AI per hari dapat diatur di `.env` (melindungi kuota langganan); bila
        terlampaui, tombol nonaktif dengan penjelasan.
  - [ ] Semua panggilan hanya dari Laravel (server); key tidak pernah dikirim ke browser.

### J. Font, operasional, dan kualitas

- **US-22**: Sebagai pengguna, saya ingin pustaka font yang menyertakan padanan font meme populer agar hasil
  mirip meme aslinya.
  - [ ] ±200 font berlisensi bebas (OFL 1.1, Apache 2.0, Ubuntu Font Licence) dibundel; **tidak ada** font
        proprietary di repo.
  - [ ] Tabel padanan tersedia, contoh usulan: Impact → Anton / Oswald / League Gothic; Arial/Helvetica →
        Arimo / Liberation Sans / Inter; Times New Roman → Tinos / Liberation Serif; Comic Sans MS →
        Comic Neue / Comic Relief; Courier New → Cousine / Liberation Mono; Georgia → Gelasio;
        Futura → Jost; Verdana → DejaVu Sans; Bebas → Bebas Neue.
  - [ ] Setiap font punya entri di `fonts/LICENSES.md` (nama, versi, lisensi, sumber, penulis) dan berkas
        lisensinya; test CI gagal bila ada font tanpa entri lisensi.

- **US-23**: Sebagai pengembang/pengguna lokal, saya ingin satu skrip untuk menyalakan seluruh layanan dan satu
  skrip untuk mengunduh model agar setup mudah di Windows.
  - [ ] `scripts/dev.ps1` (PowerShell, tanpa `&&`) menyalakan Laravel, Vite, `queue:work`, dan layanan vision
        (127.0.0.1:8100); memeriksa port bentrok terlebih dulu dan berhenti dengan pesan jelas bila bentrok.
  - [ ] Skrip unduh model menyimpan ke `vision/models/` (di-`.gitignore`), memverifikasi SHA-256, dan gagal
        bila checksum tidak cocok; aman dijalankan ulang (lewati model yang sudah valid).
  - [ ] Halaman status menampilkan kesehatan layanan vision, model yang termuat, dan provider ONNX
        (CPU/DirectML).

- **US-24**: Sebagai pemilik produk, saya ingin set uji kualitas dan catatan hasil per rilis agar mutu bisa dipantau.
  - [ ] Set uji ±30 gambar dengan kategori: latar polos, foto, teks bergaris tepi, teks miring/perspektif,
        latar bertekstur, teks di atas wajah, resolusi rendah, JPEG berkualitas rendah.
  - [ ] Skrip menjalankan pipeline otomatis pada seluruh set, menyimpan hasil + waktu per tahap, dan
        menghasilkan lembar penilaian rubrik di `docs/qa/<versi>.md`.

## 6. Kebutuhan non-fungsional

### 6.1 Lingkungan & batasan teknologi (ditetapkan)
- Web: Laravel 13 + Inertia + Vue 3; kanvas editor Konva.js.
- DB: MySQL (Laragon). Antrean: driver `database` + `php artisan queue:work`. **Tidak** memakai Horizon/Redis.
- Berkas: `storage/app` lokal (disk privat, bukan `public`).
- Layanan vision: Python 3.12 (uv), FastAPI di `127.0.0.1:8100`, ONNX Runtime (CPU; DirectML opsional).
  Model: RapidOCR (PaddleOCR ONNX), OpenCV, LaMa ONNX, MobileSAM ONNX; render Pillow/Skia.
- Tanpa Rust di MVP. Terminal: Windows PowerShell.

### 6.2 Performa
- Mesin acuan (ditetapkan T-05): laptop Windows 11, Intel Core i7-1065G7 (4 core/8 thread, 2019), RAM 16 GB,
  GPU terintegrasi Iris Plus (tidak dipakai untuk LaMa: DirectML gagal menjalankan blok FFC LaMa).
  Rincian: `docs/spikes/T-05.md`.
- K1: deteksi + hasil hapus pertama 1080p median < 5 dtk; K1b: hasil LaMa median < 12 dtk (spike T-05:
  OCR + masker ±0,5 dtk, LaMa ±4 dtk per potongan 512 di CPU; model dimuat sekali saat layanan menyala).
- Pemakaian RAM layanan vision ≤ 3 GB puncak agar nyaman di mesin 8 GB.
- Antarmuka: interaksi kanvas (geser, zoom, ubah atribut) tetap ≥ 30 fps pada gambar 1080p di desktop.
- Pemuatan halaman editor (lokal): LCP < 2,5 dtk, INP < 200 ms, CLS < 0,1 (dari Core Web Vitals, diukur Lighthouse).
- Proses > 1 dtk berjalan di antrean dengan progres yang terlihat dan bisa dibatalkan.

### 6.3 Keamanan
- Layanan vision hanya mendengarkan `127.0.0.1`; dipanggil hanya oleh Laravel, dengan token rahasia bersama
  di `.env` (persiapan bila kelak dipublikasikan).
- Laravel default `127.0.0.1`; mode LAN (untuk uji ponsel) harus diaktifkan eksplisit dan menampilkan peringatan.
- Validasi unggahan: magic bytes, ukuran, dimensi (anti decompression bomb), gambar di-decode ulang sebelum
  diproses; nama berkas di disk berupa UUID, bukan nama asli.
- CSRF aktif; semua input divalidasi Form Request; tidak ada eksekusi perintah shell dengan input pengguna.
- API key 9router hanya di `.env`, tidak pernah dikirim ke klien atau tercatat di log.
- Dependensi diaudit (`composer audit`, `npm audit`, `pip-audit`/`uv` setara) di CI.
- Berkas model diverifikasi checksum SHA-256 sebelum dimuat.

### 6.4 Data pribadi (UU PDP No. 27/2022)
- Tidak ada akun, nama, email, atau pelacakan. Data yang diproses: gambar unggahan (mungkin memuat wajah —
  data biometrik bila dipakai untuk identifikasi; Menimpa **tidak** melakukan pengenalan wajah).
- Prinsip minimisasi: EXIF/GPS dibuang; retensi 24 jam; penyimpanan permanen hanya atas persetujuan (US-18).
- Pengiriman ke pihak ketiga (lewat 9router ke penyedia AI) hanya atas persetujuan per jenis fitur, hanya potongan yang
  diperlukan, dan dijelaskan di halaman ketentuan/privasi.
- Log tidak memuat isi gambar maupun teks OCR lengkap (hanya id sesi, durasi, status).
- Halaman `/ketentuan` memuat bagian privasi singkat (apa yang disimpan, berapa lama, ke mana dikirim).

### 6.5 Aksesibilitas (WCAG 2.2 AA)
- Semua kontrol di luar kanvas dapat dioperasikan dengan papan ketik, fokus terlihat (2.4.7, 2.4.11).
- Setiap aksi seret di kanvas punya alternatif tanpa seret: input angka posisi/ukuran/rotasi (2.5.7).
- Ukuran target sentuh ≥ 24×24 px (2.5.8); di mobile, tombol utama ≥ 44×44 px.
- Kontras teks UI ≥ 4,5:1; status tidak hanya disampaikan dengan warna (masker juga punya pola/opsi warna).
- Daftar area teks di panel samping berfungsi sebagai padanan non-visual untuk kotak di kanvas; pesan
  progres/error diumumkan lewat `aria-live`.
- Bahasa halaman `lang="id"`; dialog konfirmasi label memakai elemen dialog yang dapat diakses.
- Catatan: penyuntingan kanvas itu sendiri bersifat visual; kepatuhan dinilai pada seluruh kontrol pendukung.

### 6.6 Kualitas & set uji
- Set uji ±30 gambar (§US-24) memakai gambar yang **dibuat sendiri atau berlisensi bebas** (CC0/CC-BY,
  templat meme domain publik); sumber & lisensi dicatat. Gambar yang lisensinya tidak jelas tidak di-commit.
- Rubrik 1–5 per gambar untuk tiga aspek: (a) kebersihan hapus teks, (b) kemiripan gaya, (c) kesan menyatu.
  Definisi skor: 1 = jelas rusak/tempelan, 3 = terlihat bila diperhatikan, 5 = tidak terlihat bekasnya.
- Dicatat di `docs/qa/<versi>.md` bersama waktu per tahap dan catatan kegagalan.

### 6.7 Browser & perangkat
- Didukung penuh: Chrome & Edge versi terbaru (Windows 10/11), Firefox terbaru.
- Tata letak responsif hingga lebar **360 px** (Chrome Android); di mobile panel alat menjadi lembar bawah
  (bottom sheet), kanvas dapat di-pinch-zoom, kuas mendukung sentuh.
- Safari iOS: upaya terbaik (tidak diblokir, tidak diuji formal).

### 6.8 Kesiapan dipublikasikan (tanpa diimplementasikan di MVP)
- Setiap proyek/sesi memiliki kolom pemilik (nullable) dan akses berkas melalui satu kebijakan/otorisasi
  terpusat, sehingga autentikasi & rate limit kelak bisa ditambahkan tanpa mengubah alur inti.
- Layanan vision tanpa status (stateless) per permintaan sehingga bisa dipindah ke server lain.

### 6.9 Bahasa antarmuka
- UI dalam bahasa Indonesia; string dipusatkan (siap i18n), bahasa Inggris tidak wajib di MVP.

## 7. Integrasi & dependensi eksternal

| Dependensi | Peran | Wajib? | Catatan |
|---|---|---|---|
| RapidOCR (model PaddleOCR ONNX) | Deteksi & pengenalan teks Latin | Ya | Model det + rec Latin/Inggris; diunduh via skrip |
| OpenCV | Masker huruf, inpaint cepat, estimasi noise/blur, analisis warna | Ya | |
| LaMa (ONNX) | Inpainting | Ya | Model ±200 MB; dijalankan per potongan |
| MobileSAM (ONNX: encoder + decoder) | Segmentasi klik | Ya | |
| ONNX Runtime (CPU, opsional DirectML) | Eksekusi model | Ya | DirectML opsional, fallback otomatis ke CPU |
| Pillow / skia-python | Render teks, efek, metadata | Ya | Pilihan final di ARSITEKTUR |
| Google Fonts & sumber OFL lain | Pustaka font | Ya | Dibundel di repo bersama lisensi |
| 9router ([decolua/9router](https://github.com/decolua/9router), MIT) | Proxy AI lokal (`127.0.0.1:20128/v1`, kompatibel OpenAI) ke penyedia OAuth/langganan: vision, LLM "Ide timpaan", gambar + masker | **Tidak** | Dinyalakan pengguna; dipanggil hanya dari Laravel; `NINEROUTER_ENABLED`, base URL, API key & nama model di `.env` |
| Laragon (PHP, MySQL) | Runtime lokal | Ya | |
| uv | Manajemen Python 3.12 | Ya | |

Tidak ada integrasi pembayaran, email, WhatsApp, atau analytics pihak ketiga.

## 8. Asumsi, risiko, pertanyaan terbuka

### 8.1 Asumsi
- **A1** Satu pengguna, satu komputer; tidak ada akses bersamaan yang perlu dikunci selain antar-tab.
- **A2** Hanya aksara Latin; teks lurus (boleh berotasi/miring/perspektif), tidak melengkung.
- **A3** Target K1/K1b dicapai dengan memproses per potongan area teks; untuk gambar yang seluruhnya tertutup
  teks, waktu boleh melampaui target (dicatat).
- **A4** "Berjalan baik di 360 px" diverifikasi dengan emulasi perangkat di DevTools dan, opsional, ponsel
  nyata lewat mode LAN yang diaktifkan manual. Di HTTP non-localhost, tempel clipboard via API dapat
  dibatasi browser; unggah berkas tetap berfungsi.
- **A5** Pengguna menyediakan perangkat dengan ruang disk ≥ 2 GB untuk model, font, dan berkas sesi.
- **A6** Fitur AI hanya memakai penyedia yang tersambung lewat OAuth terverifikasi (langganan) di 9router, sehingga
  Menimpa tidak menimbulkan biaya per panggilan; yang dijaga adalah kuota langganan (batas panggilan harian).
  Bila pengguna kelak memakai penyedia berbayar per token di 9router, biayanya di luar kendali Menimpa.

### 8.2 Risiko kasus sulit & penanganan mode manual

| Kasus | Mengapa sulit | Gejala otomatis | Penanganan (otomatis + manual) |
|---|---|---|---|
| **Teks di atas wajah** | Inpainting harus "mengarang" mata/mulut/kontur wajah; LaMa cenderung menghasilkan noda kabur atau fitur wajah yang aneh. Masker huruf juga bisa salah memasukkan alis/bibir berwarna gelap. | Wajah tampak luntur, simetri rusak, kulit bernoda. | (1) Masker presisi per huruf meminimalkan area yang di-inpaint; (2) **kuas Kurangi** untuk mengeluarkan fitur wajah dari masker; (3) **kuas Pulihkan** untuk mengembalikan piksel asli yang rusak; (4) alih-alih menghapus total, **biarkan teks baru menutupi** area (teks baru sedikit lebih besar/tebal dengan outline) sehingga sisa bekas tersembunyi; (5) opsi "Perbaiki dengan AI" bila 9router aktif; (6) pengaman tetap: label & metadata — wajah orang nyata adalah risiko penyalahgunaan terbesar sehingga ketentuan menegaskan larangan peniruan. |
| **Latar bertekstur** (kain, rumput, bata, pola, foto ramai) | Pola berulang/tajam sulit dilanjutkan secara konsisten; masker per huruf bisa "bocor" ke tekstur bila warnanya mirip teks. | Bekas teks terlihat sebagai area halus/blur atau pola patah; masker mencakup bagian latar. | (1) LaMa cukup kuat untuk pola berulang — gunakan konteks potongan yang lebih lebar (pengaturan "konteks inpaint"); (2) atur **dilasi masker** dan ulangi; (3) **kuas Tambah/Kurangi** untuk merapikan masker yang bocor; (4) penyamaan tekstur (noise/grain) dioleskan juga ke area inpaint agar ketajamannya sama; (5) bila tetap kurang, gunakan desain "teks menutupi" seperti di atas. |
| **Resolusi rendah / JPEG buruk** | Huruf hanya beberapa piksel; tepi tercampur artefak JPEG sehingga OCR, masker per huruf, dan pencocokan font tidak andal. | Teks tidak terdeteksi, masker berupa gumpalan, kandidat font acak. | (1) **Tambah area teks manual** (US-04) dan ketik isi lama; (2) masker otomatis beralih ke strategi "kotak + warna dominan" dan dilebarkan; pengguna merapikan dengan kuas; (3) aplikasi menampilkan **peringatan "keyakinan rendah"** pada kandidat font sehingga pengguna memilih manual dari kategori; (4) penyamaan tekstur sengaja menurunkan kualitas teks baru (blur + artefak JPEG) agar setara — ini justru kunci kesan menyatu; (5) super-resolution di luar MVP. |
| Outline tebal/glow/gradien | Satu huruf terdiri dari beberapa lapisan warna; deteksi parameter outline bisa meleset. | Outline baru terlalu tipis/tebal; gradien hilang. | Semua parameter manual (US-08); gradien isi tidak didukung di MVP → pilih warna rata terdekat (risiko diterima). |
| Teks melengkung/sangat terdistorsi | Di luar kemampuan model 4-titik. | Kotak deteksi terpecah; render lurus. | Hapus tetap bisa (masker + kuas); teks baru dirender lurus/perspektif — keterbatasan dicatat. |
| Font tidak ada padanannya | Pustaka ±200 font tidak mencakup semua gaya. | Top-5 tidak pas. | Pilih manual dari pustaka; pengguna dapat menambah font OFL sendiri? → **pertanyaan terbuka Q3**. |

### 8.3 Risiko lain

| Risiko | Dampak | Mitigasi |
|---|---|---|
| LaMa di CPU ±4 dtk per potongan (terukur T-05) | Hasil halus terasa lambat | Hasil cepat OpenCV tampil dulu (K1), LaMa menyusul di latar (K1b); thread ONNX = core fisik; cari ekspor LaMa ukuran dinamis bila K1b gagal. |
| Pita teks lebar (±270 × 1.500 px) dipaksa ke 512 × 512 | Hasil LaMa kabur/terdistorsi | Strategi potongan ditentukan di T-16 (ubin skala asli atau ekspor ukuran dinamis), dibandingkan di set uji T-18. |
| RAM habis saat semua model dimuat (LaMa + SAM + OCR) di mesin 8 GB | Layanan crash | Muat malas (lazy) per model, bebaskan sesi SAM yang tidak terpakai, batas dimensi gambar. |
| Penyalahgunaan (hoaks, peniruan media/tokoh) | Kerugian pihak lain, risiko hukum (UU ITE) | Label default + konfirmasi, metadata wajib, ketentuan + persetujuan awal, prompt sistem LLM yang menolak; tidak ada fitur meniru logo/watermark media. Batasan: label bisa dipotong dan metadata bisa dibuang oleh pihak yang berniat buruk — pengaman ini mengurangi, bukan menghilangkan, risiko. |
| Lisensi font/model | Pelanggaran lisensi | Hanya font OFL/Apache/UFL, `LICENSES.md` + test CI; lisensi model dicatat di `vision/models/README.md` (LaMa: Apache-2.0, MobileSAM: Apache-2.0, PaddleOCR: Apache-2.0 — diverifikasi ulang di Fase 2). |
| Hak cipta gambar meme di set uji | Pelanggaran hak cipta | Gunakan gambar buatan sendiri/CC0; jangan commit gambar yang lisensinya tidak jelas. |
| Tidak ada model di 9router yang bisa mengeluarkan gambar dari gambar + masker | Fitur "Perbaiki dengan AI" tidak tersedia | Dibuktikan di awal T-31; nama model di `.env`; fitur opsional dan disembunyikan bila tak didukung; alur lokal tetap lengkap. |
| Kuota langganan habis / penyedia membatasi | Fitur AI gagal sementara | Batas panggilan harian, konfirmasi per panggilan untuk edit gambar, pesan jelas saat 429/kuota habis, nonaktif default. |
| Ketentuan layanan penyedia langganan (OAuth) mungkin membatasi pemakaian lewat proxy/aplikasi lain | Akun penyedia dibatasi | Pengguna memilih sendiri penyedia & akun di 9router; README mengingatkan untuk membaca ketentuan penyedia; Menimpa tidak menyimpan kredensial OAuth. |
| 9router mati/berubah API | Fitur AI hilang | Cek kesehatan sebelum menampilkan tombol; hanya memakai endpoint standar OpenAI (`/v1/models`, `/v1/chat/completions`, `/v1/images/generations`). |
| Proses jangka panjang di Windows (queue worker, uvicorn) berhenti diam-diam | Tugas macet | `dev.ps1` memantau proses; halaman status; job timeout & retry terbatas. |
| DirectML tidak stabil pada GPU tertentu | Crash/hasil salah | Default CPU; DirectML opt-in dengan fallback otomatis. |

### 8.4 Pertanyaan terbuka (tidak memblokir Gerbang 1)
- **Q1** Nama pemilik produk untuk kolom "Pemilik" di dokumen.
- ~~**Q2** Spesifikasi mesin acuan~~ — terjawab T-05: i7-1065G7, 16 GB (§6.2).
- **Q3** Bolehkah pengguna menambahkan font OFL sendiri lewat UI (berkas tidak di-commit), atau pustaka
  hanya yang dibundel?
- **Q4** Model 9router spesifik (dari penyedia OAuth) untuk vision, LLM, dan gambar + masker, serta batas
  panggilan harian awal (contoh di `.env.example`, bukan nilai asli).
- **Q5** Perlukan ekspor WebP? (Saat ini hanya PNG/JPG sesuai permintaan.)
- **Q6** Apakah label "Editan / Parodi" boleh diganti teksnya (mis. "Parodi" saja / "Edited"), atau teks tetap?
  Usulan MVP: pilihan dari daftar tetap, tidak bebas.

## Riwayat perubahan

| Versi | Tanggal | Perubahan | Persetujuan |
|---|---|---|---|
| 0.1 | 10 Des 2026 | Draf awal | Gerbang 1 ✅ |
| 0.2 | 11 Des 2026 | Integrasi AI opsional: **OpenRouter → 9router** (proxy lokal, API key dari dasbor 9router, penyedia OAuth/langganan). Estimasi biaya USD diganti informasi kuota langganan + batas panggilan harian. "Perbaiki dengan AI" lewat model yang mengeluarkan gambar, dibuktikan di T-31. 9router hanya dicek, tidak dinyalakan Menimpa. | ✅ 11 Des 2026 |
| 0.3 | 11 Des 2026 | Hasil spike T-05: K1 menjadi "hasil hapus pertama" (OpenCV cepat) < 5 dtk + K1b hasil LaMa < 12 dtk; metode "Otomatis" (cepat lalu LaMa); mesin acuan ditetapkan (Q2 terjawab). | ✅ 11 Des 2026 |
