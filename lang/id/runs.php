<?php

/*
| Teks proses berat (run): pesan galat API & job, serta teks progres yang diumumkan lewat aria-live.
| Kode galat = kunci `errors.*`; kode dari vision dipetakan di App\Services\Vision\VisionClient.
*/

return [
    'type' => [
        'detect' => 'Mendeteksi teks',
        'mask' => 'Membuat masker teks',
        'erase' => 'Menghapus teks',
        'refine' => 'Menghaluskan hasil hapus',
        'erase_mask' => 'Menghapus ulang area masker',
        'style' => 'Membaca gaya teks',
        'font_match' => 'Mencari font yang mirip',
        'render' => 'Menggambar teks',
        'export' => 'Mengekspor gambar',
        'ai_fix' => 'Memperbaiki dengan AI',
        'ai_rank' => 'Mengurutkan font dengan AI',
        'ai_ideas' => 'Mencari ide teks dengan AI',
    ],
    'status' => [
        'queued' => ':type: menunggu giliran…',
        'running' => ':type… :progress%',
        'done' => ':type: selesai.',
        'failed' => ':type gagal. :message',
        'cancelled' => ':type dibatalkan.',
        'superseded' => ':type dilewati karena area sudah diubah.',
    ],
    'queued_hint' => 'Proses belum dimulai. Pastikan antrean berjalan (./scripts/dev.ps1) atau buka halaman Status.',
    'cancel' => 'Batalkan',
    'errors' => [
        'run_type_unsupported' => 'Proses ini belum tersedia di versi ini.',
        'run_timeout' => 'Proses terlalu lama dan dihentikan. Coba lagi atau gunakan gambar yang lebih kecil.',
        'project_expired' => 'Proyek sudah kedaluwarsa.',
        'server_error' => 'Terjadi kesalahan saat memproses. Coba lagi.',
        'invalid_params' => 'Pengaturan proses tidak valid.',
        'vision_unavailable' => 'Layanan pengolah gambar belum berjalan. Jalankan ./scripts/dev.ps1 lalu coba lagi.',
        'vision_auth' => 'Layanan pengolah gambar menolak akses. Samakan VISION_TOKEN di .env dan vision/.env, lalu mulai ulang.',
        'vision_busy' => 'Layanan pengolah gambar sedang sibuk. Coba lagi sebentar lagi.',
        'vision_timeout' => 'Layanan pengolah gambar terlalu lama menjawab. Coba lagi.',
        'vision_error' => 'Layanan pengolah gambar mengalami galat. Coba lagi; bila berulang, lihat halaman Status.',
        'vision_bad_response' => 'Layanan pengolah gambar memberi jawaban yang tidak dikenali. Pastikan versinya sama dengan aplikasi.',
        'unsupported_format' => 'Jenis berkas tidak didukung.',
        'corrupt_image' => 'Gambar rusak atau tidak lengkap.',
        'image_too_large' => 'Resolusi gambar terlalu besar.',
        'animated_image' => 'Gambar bergerak (animasi) tidak didukung.',
        'file_too_large' => 'Berkas terlalu besar.',
        'regions_changed' => 'Area yang dipilih sudah berubah atau dihapus. Pilih ulang area lalu coba lagi.',
        'nothing_to_erase' => 'Tidak ada teks yang bisa dihapus di area ini.',
        'mask_unchanged' => 'Masker belum diubah sejak hapus terakhir; tidak ada yang perlu dihapus ulang.',
        'document_full' => 'Proyek sudah memuat terlalu banyak tambalan. Ekspor hasilnya atau mulai proyek baru.',
        'text_layers_full' => 'Proyek sudah memuat terlalu banyak lapisan teks. Hapus lapisan yang tidak dipakai lalu coba lagi.',
        'model_missing' => 'Model AI lokal belum diunduh. Jalankan ./scripts/download-models.ps1, lalu coba lagi.',
    ],
];
