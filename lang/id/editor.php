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
        'empty_hint' => 'Tandai teksnya sendiri dengan alat "Tambah area teks".',
        'add_manual' => 'Tambah area teks',
        'add_manual_soon' => 'Alat ini hadir di pembaruan berikutnya.',
        'canvas_hint' => 'Klik kotak untuk memilih; Shift atau Ctrl + klik untuk memilih beberapa; Esc mengosongkan pilihan.',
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
