<?php

/*
| Isi halaman /ketentuan. Versi ketentuan ada di config/menimpa.php (`terms_version`). Bila isi di sini
| berubah, test TermsTest gagal sampai versi dinaikkan dan sidik jari isi diperbarui, sehingga pengguna
| diminta menyetujui ulang. Placeholder :hours diganti nilai retensi dari konfigurasi.
*/

return [
    'updated' => '11 Desember 2026',
    'title' => 'Ketentuan penggunaan & privasi',

    'summary' => [
        'heading' => 'Ringkasan',
        'intro' => 'Menimpa dibuat untuk meme, parodi, dan hiburan. Hasilnya sengaja dibuat meyakinkan, jadi ada aturan yang wajib Anda patuhi:',
        'points' => [
            'Jangan memakai hasil editan untuk menipu: hoaks, berita palsu, atau meniru media, instansi, merek, maupun tokoh nyata agar orang percaya itu asli.',
            'Setiap ekspor diberi label "Editan / Parodi" (aktif secara bawaan) dan metadata bahwa gambar telah diedit dengan Menimpa.',
            'Gambar hanya disimpan di komputer ini dan dihapus otomatis :hours jam setelah aktivitas terakhir, kecuali Anda memilih "Simpan proyek".',
            'Tidak ada yang dikirim ke internet, kecuali Anda menyalakan fitur AI opsional dan menyetujuinya per fitur.',
        ],
        'read_more' => 'Baca ketentuan lengkap',
    ],

    'sections' => [
        [
            'id' => 'tujuan',
            'heading' => 'Untuk apa Menimpa',
            'paragraphs' => [
                'Menimpa adalah editor lokal untuk mengganti teks atau sebagian gambar pada meme agar hasilnya menyatu dengan gambar asli. Aplikasi ini ditujukan untuk humor, parodi, satire, dan kreativitas pribadi.',
            ],
        ],
        [
            'id' => 'larangan',
            'heading' => 'Larangan',
            'paragraphs' => ['Anda dilarang memakai Menimpa atau hasilnya untuk:'],
            'items' => [
                'Menyebarkan hoaks, disinformasi, atau berita palsu, termasuk tangkapan layar atau kutipan yang direkayasa.',
                'Meniru media berita, instansi pemerintah, perusahaan, merek, atau tokoh nyata dengan tujuan menipu atau menyesatkan.',
                'Memfitnah, mencemarkan nama baik, memeras, atau melecehkan orang lain.',
                'Ujaran kebencian berdasarkan suku, agama, ras, antargolongan, gender, atau disabilitas.',
                'Konten pornografi, terutama yang melibatkan anak, serta konten kekerasan atau terorisme.',
                'Melanggar hak cipta, hak merek, atau hak privasi orang lain.',
                'Perbuatan lain yang melanggar hukum, termasuk UU ITE dan UU Pelindungan Data Pribadi.',
            ],
        ],
        [
            'id' => 'label-metadata',
            'heading' => 'Label "Editan / Parodi" & metadata',
            'paragraphs' => [
                'Setiap proyek baru memiliki label kecil "Editan / Parodi" yang ikut tercetak pada gambar saat diekspor. Anda boleh memindahkan, mengecilkan (dengan batas minimum agar tetap terbaca), atau mengubah opasitasnya.',
                'Label hanya bisa dimatikan per proyek melalui dialog konfirmasi. Dengan mematikannya, Anda menyatakan tidak akan memakai gambar itu untuk menipu.',
                'Setiap ekspor juga menyematkan metadata (XMP serta EXIF atau teks PNG) bahwa gambar telah diedit dengan Menimpa, versi aplikasi, waktu ekspor, dan status label. Jangan menghapus metadata ini untuk menyamarkan bahwa gambar sudah diedit.',
            ],
        ],
        [
            'id' => 'privasi',
            'heading' => 'Privasi singkat',
            'items' => [
                'Yang disimpan: gambar asli yang sudah dibersihkan dari EXIF/GPS, masker, hasil antara, hasil ekspor, riwayat editan, dan pengaturan aplikasi. Tidak ada akun, nama, email, pelacakan, atau analitik.',
                'Di mana: hanya di komputer ini, di folder penyimpanan aplikasi. Layanan pengolah gambar berjalan di komputer yang sama dan tidak menyimpan berkas setelah permintaan selesai.',
                'Berapa lama: berkas proyek dihapus otomatis :hours jam setelah aktivitas terakhir. Proyek yang Anda simpan dengan "Simpan proyek" tidak dihapus otomatis sampai Anda menghapusnya. Anda bisa menghapus proyek kapan saja.',
                'Ke mana dikirim: secara bawaan tidak ke mana pun. Fitur AI opsional mengirim potongan gambar atau teks lewat 9router (aplikasi proxy AI yang Anda jalankan sendiri) ke penyedia AI yang Anda sambungkan di sana. Pengiriman ini hanya terjadi setelah Anda menyetujuinya per jenis fitur, dan hanya bagian yang diperlukan.',
                'Wajah: Menimpa tidak melakukan pengenalan wajah dan tidak mencoba mengenali siapa pun di dalam gambar.',
            ],
        ],
        [
            'id' => 'tanggung-jawab',
            'heading' => 'Tanggung jawab',
            'paragraphs' => [
                'Anda bertanggung jawab penuh atas gambar yang Anda unggah dan atas cara Anda memakai atau menyebarkan hasilnya. Label dan metadata membantu orang lain mengenali editan, tetapi tidak menghapus tanggung jawab Anda.',
            ],
        ],
    ],

    'form' => [
        'heading' => 'Persetujuan',
        'checkbox' => 'Saya sudah membaca ketentuan ini dan tidak akan memakai Menimpa untuk menipu atau melanggar hukum.',
        'submit' => 'Setujui dan lanjutkan',
        'submitting' => 'Menyimpan…',
        'must_check' => 'Centang pernyataan di atas terlebih dahulu.',
        'reaccept' => 'Ketentuan telah diperbarui sejak terakhir Anda setujui. Mohon baca dan setujui versi terbaru.',
        'failed' => 'Persetujuan gagal disimpan. Coba lagi.',
    ],

    'accepted' => 'Anda telah menyetujui ketentuan versi :version pada :date.',
    'back_home' => 'Kembali ke beranda',
];
