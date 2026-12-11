<?php

/*
| Teks unggah gambar: dipakai halaman beranda (prop `upload`) dan pesan galat API /api/v1/projects.
| Placeholder :mb, :side, :mp diisi dari config('menimpa.upload').
*/

return [
    'heading' => 'Mulai dari gambar',
    // \u{00A0}: angka dan satuan tidak terpisah baris di layar sempit.
    'hint' => "Seret gambar ke sini, tempel dengan Ctrl+V, atau pilih berkas. JPG, PNG, atau WebP, maksimal :mb\u{00A0}MB dan :side\u{00A0}px.",
    'choose' => 'Pilih gambar',
    'drop_here' => 'Lepaskan untuk mengunggah',
    'uploading' => 'Mengunggah dan menyiapkan gambar…',
    'privacy' => 'Metadata seperti lokasi GPS dibuang otomatis. Gambar hanya disimpan di komputer ini.',

    'errors' => [
        'required' => 'Pilih gambar yang akan diunggah.',
        'upload_failed' => 'Berkas gagal diunggah. Coba lagi.',
        'file_too_large' => 'Berkas terlalu besar. Maksimal :mb MB.',
        'unsupported_format' => 'Jenis berkas tidak didukung. Gunakan gambar JPG, PNG, atau WebP.',
        'animated_image' => 'Gambar bergerak (animasi) tidak didukung. Gunakan gambar diam.',
        'corrupt_image' => 'Gambar rusak atau tidak lengkap. Coba simpan ulang gambarnya lalu unggah lagi.',
        'image_too_large' => 'Resolusi gambar terlalu besar. Maksimal sisi terpanjang :side px dan :mp megapiksel.',
        'too_many_files' => 'Unggah satu gambar saja.',
        'clipboard_empty' => 'Clipboard tidak berisi gambar. Salin gambarnya dulu, lalu tekan Ctrl+V.',
        'vision_unavailable' => 'Layanan pengolah gambar belum berjalan. Jalankan ./scripts/dev.ps1 lalu coba lagi.',
    ],
];
