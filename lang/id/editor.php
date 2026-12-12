<?php

/*
| Teks halaman editor (/proyek/{id}). Placeholder diisi di klien dengan fill() (resources/js/lib/format.ts).
*/

return [
    'title' => 'Editor',
    'back_home' => 'Unggah gambar lain',
    'canvas_label' => 'Kanvas gambar :width × :height piksel. Gunakan panah untuk menggeser, + dan − untuk zoom, 0 untuk menyesuaikan layar.',
    'image_info' => ':width × :height px',
    'loading_image' => 'Memuat gambar…',
    'image_failed' => 'Gambar gagal dimuat. Muat ulang halaman.',

    'toolbar' => [
        'label' => 'Alat editor',
        'undo' => 'Urungkan',
        'undo_named' => 'Urungkan: :action',
        'redo' => 'Ulangi',
        'redo_named' => 'Ulangi: :action',
        'shortcut_undo' => 'Ctrl+Z',
        'shortcut_redo' => 'Ctrl+Y',
        'zoom_in' => 'Perbesar',
        'zoom_out' => 'Perkecil',
        'zoom_fit' => 'Sesuaikan layar',
        'zoom_actual' => 'Ukuran asli (100%)',
        'zoom_value' => 'Zoom (%)',
        'compare' => 'Bandingkan',
        'hold_original' => 'Tahan: lihat asli',
        'hold_original_hint' => 'Tahan tombol ini atau tombol Spasi untuk melihat gambar asli.',
    ],

    'compare' => [
        'slider' => 'Posisi pembatas sebelum/sesudah (%)',
        'before' => 'Sebelum',
        'after' => 'Sesudah',
        'showing_original' => 'Menampilkan gambar asli',
    ],

    'view' => [
        'heading' => 'Tampilan',
        'center_x' => 'Pusat X (px)',
        'center_y' => 'Pusat Y (px)',
    ],

    'panel' => [
        'label' => 'Panel editor',
        'open' => 'Buka panel',
        'close' => 'Tutup panel',
        'project' => 'Proyek',
        'history' => 'Riwayat',
        'history_steps' => ':undo langkah dapat diurungkan, :redo dapat diulangi.',
        'history_current' => 'Langkah terakhir: :action',
        'tools_soon' => 'Hapus & ganti teks hadir di pembaruan berikutnya.',
    ],

    'regions' => [
        'heading' => 'Area teks',
        'granularity' => 'Tampilkan per',
        'line' => 'Baris',
        'word' => 'Kata',
        'list_label' => 'Daftar area teks',
        'item' => ':text (keyakinan :score%)',
        'item_no_score' => ':text',
        'untitled' => 'Area tanpa teks',
        'select_all' => 'Pilih semua',
        'clear' => 'Kosongkan pilihan',
        'selected' => ':count dari :total area dipilih',
        'none_selected' => 'Belum ada area dipilih.',
        'detect' => 'Deteksi teks',
        'redetect' => 'Deteksi ulang',
        'not_detected' => 'Teks di gambar ini belum dideteksi.',
        'auto_off' => 'Deteksi otomatis dimatikan di Pengaturan.',
        'found' => ':lines baris teks ditemukan.',
        'empty' => 'Tidak ada teks yang terdeteksi di gambar ini.',
        'empty_hint' => 'Tandai teksnya sendiri dengan "Tambah area teks": seret kotak di kanvas, lalu atur titik sudutnya.',
        'add_manual' => 'Tambah area teks',
        'item_block' => 'Blok: :text',
        'tools' => 'Alat area',
        'draw' => 'Gambar area',
        'draw_hint' => 'Seret di kanvas untuk menggambar kotak area teks. Esc untuk batal.',
        'add_center' => 'Tambah di tengah',
        'selected_heading' => 'Area terpilih',
        'selected_block' => 'Blok gabungan',
        'old_text' => 'Isi teks lama',
        'old_text_hint' => 'Ketik manual bila OCR tidak terbaca atau salah.',
        'save_text' => 'Simpan teks',
        'corners' => 'Titik sudut (px)',
        'corner_hint' => 'Seret titik putih di kanvas, atau ubah angkanya di sini.',
        'corner_names' => ['tl' => 'Kiri atas', 'tr' => 'Kanan atas', 'br' => 'Kanan bawah', 'bl' => 'Kiri bawah'],
        'corner_x' => ':corner, X',
        'corner_y' => ':corner, Y',
        'delete' => 'Hapus area',
        'merge' => 'Gabung jadi blok',
        'merge_hint' => 'Gabungkan baris terpilih menjadi satu blok teks.',
        'split' => 'Pisah blok',
        'words_readonly' => 'Kata tidak dapat diubah. Beralih ke mode Baris untuk mengubah atau menggabung area.',
        'notices' => [
            'added' => 'Area ditambahkan.',
            'saved' => 'Area disimpan.',
            'deleted' => 'Area dihapus.',
            'merged' => 'Area digabung menjadi blok.',
            'splitted' => 'Blok dipisah kembali.',
        ],
        'canvas_hint' => 'Klik kotak untuk memilih; Shift atau Ctrl + klik untuk memilih beberapa; Esc mengosongkan pilihan.',
        'manual_badge' => 'manual',
    ],
    // Lapisan masker teks (T-15): pratinjau piksel yang akan dihapus.
    'mask' => [
        'heading' => 'Masker teks',
        'show' => 'Tampilkan masker area terpilih',
        'show_hint' => 'Masker menandai piksel yang akan dihapus: isi huruf, garis tepi, dan bayangan.',
        'dilate' => 'Pelebaran masker (px)',
        'dilate_hint' => 'Lebarkan bila sisa tepi atau bayangan masih terlihat. 0–:max px.',
        'color' => 'Warna masker',
        'colors' => [
            'red' => 'Merah',
            'blue' => 'Biru',
            'green' => 'Hijau',
            'magenta' => 'Magenta',
            'yellow' => 'Kuning',
        ],
        'style' => 'Gaya masker',
        'styles' => [
            'fill' => 'Isi transparan',
            'hatch' => 'Arsir dengan garis tepi',
        ],
        'pick_first' => 'Pilih area teks dulu untuk melihat maskernya.',
        'building' => 'Membuat masker…',
        'ready' => 'Masker siap untuk :count area (pelebaran :dilate px).',
        'low_confidence' => ':count area memakai kotak penuh karena hurufnya kurang jelas terpisah dari latar:',
        'retry' => 'Buat ulang masker',
        'settings_failed' => 'Pelebaran dipakai, tetapi belum tersimpan sebagai pengaturan.',
    ],

    'region_errors' => [
        'invalid_polygon' => 'Area harus terdiri dari 4 titik sudut berupa angka.',
        'out_of_bounds' => 'Semua titik sudut harus berada di dalam gambar.',
        'too_small' => 'Area terlalu kecil.',
        'self_intersecting' => 'Sisi area tidak boleh saling bersilangan. Periksa urutan titik sudut.',
        'nothing_to_update' => 'Tidak ada perubahan yang dikirim.',
        'word_locked' => 'Titik sudut kata tidak dapat diubah. Ubah barisnya di mode Baris.',
        'merge_invalid' => 'Pilih minimal dua baris atau area (bukan kata, dan belum tergabung dalam blok).',
        'not_a_block' => 'Hanya blok gabungan yang dapat dipisah.',
        'failed' => 'Perubahan area gagal disimpan. Coba lagi.',
    ],

    'status' => [
        'saving' => 'Menyimpan perubahan…',
        'undone' => 'Diurungkan: :action',
        'redone' => 'Diulangi: :action',
    ],

    // Kunci aksi revisi (project_revisions.action) → teks riwayat.
    'actions' => [
        'create' => 'Gambar diunggah',
        'unknown' => 'Perubahan',
    ],

    // Teks label "Editan / Parodi" (PRD Q6), juga untuk pratinjau di kanvas.
    'label_texts' => [
        'editan_parodi' => 'Editan / Parodi',
        'parodi' => 'Parodi',
        'edited' => 'Edited',
    ],

    'errors' => [
        'revision_conflict' => 'Proyek ini diubah di tab lain. Editor sudah memuat versi terbaru.',
        'nothing_to_undo' => 'Tidak ada langkah yang bisa diurungkan.',
        'nothing_to_redo' => 'Tidak ada langkah yang bisa diulangi.',
        'save_failed' => 'Perubahan gagal disimpan. Editor kembali ke versi tersimpan terakhir.',
    ],
];
