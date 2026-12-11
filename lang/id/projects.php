<?php

/*
| Teks daftar proyek (beranda), simpan proyek, dan sisa waktu (editor). :hours = retensi dari konfigurasi.
*/

return [
    'list' => [
        'active_heading' => 'Sesi aktif',
        'saved_heading' => 'Proyek tersimpan',
        'active_hint' => 'Dihapus otomatis :hours jam setelah aktivitas terakhir, kecuali disimpan.',
        'open' => 'Buka',
        'delete' => 'Hapus',
        'thumbnail_alt' => 'Pratinjau proyek :width × :height px',
        'size' => ':width × :height px',
        'saved_on' => 'Disimpan :date',
    ],

    'remaining' => [
        'label' => 'Dihapus otomatis dalam :time',
        'soon' => 'Dihapus otomatis kurang dari 1 menit lagi',
        'saved' => 'Tersimpan permanen di komputer ini',
        'hours' => ':count jam',
        'minutes' => ':count menit',
    ],

    'save' => [
        'button' => 'Simpan proyek',
        'unsave' => 'Batalkan simpan',
        'dialog_title' => 'Simpan proyek ini?',
        'dialog_body' => 'Proyek yang disimpan tidak dihapus otomatis setelah :hours jam. Gambar asli dan semua editan tetap ada di komputer ini sampai Anda menghapusnya sendiri dari beranda.',
        'consent' => 'Saya setuju proyek ini disimpan permanen di komputer ini.',
        'confirm' => 'Ya, simpan',
        'cancel' => 'Batal',
        'consent_required' => 'Centang persetujuan untuk menyimpan proyek.',
        'saved' => 'Proyek disimpan.',
        'unsaved' => 'Simpan dibatalkan. Proyek akan dihapus otomatis :hours jam setelah aktivitas terakhir.',
    ],

    'delete' => [
        'dialog_title' => 'Hapus proyek ini?',
        'dialog_body' => 'Gambar asli, editan, dan semua berkas proyek ini dihapus dari komputer ini. Tindakan ini tidak bisa dibatalkan.',
        'confirm' => 'Ya, hapus',
        'cancel' => 'Batal',
        'deleted' => 'Proyek dihapus.',
    ],

    'failed' => 'Permintaan gagal. Coba lagi.',
];
