<?php

return [
    'title' => 'Pengaturan',
    'retention' => [
        'heading' => 'Penyimpanan',
        'body' => 'Sesi yang tidak disimpan dihapus otomatis :hours jam setelah aktivitas terakhir. Nilai ini diatur lewat MENIMPA_RETENTION_HOURS di berkas .env.',
    ],
    'detection' => [
        'heading' => 'Deteksi teks',
        'auto' => 'Deteksi teks otomatis setelah gambar diunggah',
        'hint' => 'Bila dimatikan, deteksi dijalankan lewat tombol "Deteksi teks" di editor.',
        'saved' => 'Pengaturan disimpan.',
        'failed' => 'Pengaturan gagal disimpan. Coba lagi.',
    ],
    'prune' => [
        'heading' => 'Bersihkan file lama',
        'body' => 'Hapus sekarang berkas sesi yang sudah kedaluwarsa dan folder yang tidak lagi terhubung ke proyek mana pun. Proyek tersimpan tidak ikut dihapus.',
        'check' => 'Periksa file lama',
        'checking' => 'Memeriksa…',
        'nothing' => 'Tidak ada file lama. Semua bersih.',
        'dialog_title' => 'Hapus file lama?',
        'dialog_body' => ':projects proyek kedaluwarsa dan :orphans folder yatim, total :files berkas (:size), akan dihapus permanen.',
        'confirm' => 'Ya, hapus',
        'cancel' => 'Batal',
        'done' => 'Selesai: :files berkas (:size) dihapus.',
        'confirm_required' => 'Konfirmasi diperlukan untuk menghapus file.',
        'failed' => 'Pembersihan gagal. Coba lagi.',
    ],
    'back_home' => 'Kembali ke beranda',
];
