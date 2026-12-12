import type { ProjectStrings, ProjectSummary, SettingsStrings } from '@/types/projects';
import type { UploadStrings } from '@/types/upload';

export const uploadStrings: UploadStrings = {
    heading: 'Mulai dari gambar',
    hint: 'Seret, tempel, atau pilih.',
    choose: 'Pilih gambar',
    drop_here: 'Lepaskan untuk mengunggah',
    uploading: 'Mengunggah…',
    privacy: 'GPS dibuang.',
    errors: {
        required: 'Pilih gambar.',
        upload_failed: 'Gagal.',
        file_too_large: 'Terlalu besar.',
        unsupported_format: 'Jenis tidak didukung.',
        animated_image: 'Animasi.',
        corrupt_image: 'Rusak.',
        image_too_large: 'Resolusi besar.',
        too_many_files: 'Satu saja.',
        clipboard_empty: 'Clipboard kosong.',
        vision_unavailable: 'Vision mati.',
    },
    maxBytes: 100,
    mimes: ['image/jpeg', 'image/png', 'image/webp'],
};

export const projectStrings: ProjectStrings = {
    list: {
        active_heading: 'Sesi aktif',
        saved_heading: 'Proyek tersimpan',
        active_hint: 'Dihapus otomatis 24 jam setelah aktivitas terakhir, kecuali disimpan.',
        open: 'Buka',
        delete: 'Hapus',
        thumbnail_alt: 'Pratinjau proyek :width × :height px',
        size: ':width × :height px',
        saved_on: 'Disimpan :date',
    },
    remaining: {
        label: 'Dihapus otomatis dalam :time',
        soon: 'Dihapus otomatis kurang dari 1 menit lagi',
        saved: 'Tersimpan permanen di komputer ini',
        hours: ':count jam',
        minutes: ':count menit',
    },
    save: {
        button: 'Simpan proyek',
        unsave: 'Batalkan simpan',
        dialog_title: 'Simpan proyek ini?',
        dialog_body: 'Tidak dihapus otomatis.',
        consent: 'Saya setuju.',
        confirm: 'Ya, simpan',
        cancel: 'Batal',
        consent_required: 'Centang persetujuan.',
        saved: 'Proyek disimpan.',
        unsaved: 'Simpan dibatalkan.',
    },
    delete: {
        dialog_title: 'Hapus proyek ini?',
        dialog_body: 'Tidak bisa dibatalkan.',
        confirm: 'Ya, hapus',
        cancel: 'Batal',
        deleted: 'Proyek dihapus.',
    },
    failed: 'Gagal.',
};

export const settingsStrings: SettingsStrings = {
    title: 'Pengaturan',
    retention: { heading: 'Penyimpanan', body: 'Dihapus setelah 24 jam.' },
    detection: {
        heading: 'Deteksi teks',
        auto: 'Deteksi teks otomatis setelah gambar diunggah',
        hint: 'Bila dimatikan, pakai tombol di editor.',
        saved: 'Pengaturan disimpan.',
        failed: 'Pengaturan gagal disimpan.',
    },
    prune: {
        heading: 'Bersihkan file lama',
        body: 'Hapus berkas kedaluwarsa.',
        check: 'Periksa file lama',
        checking: 'Memeriksa…',
        nothing: 'Tidak ada file lama.',
        dialog_title: 'Hapus file lama?',
        dialog_body: ':projects proyek, :orphans folder, :files berkas (:size).',
        confirm: 'Ya, hapus',
        cancel: 'Batal',
        done: 'Selesai: :files berkas (:size) dihapus.',
        confirm_required: 'Konfirmasi diperlukan.',
        failed: 'Gagal.',
    },
    back_home: 'Kembali ke beranda',
};

export function makeProject(overrides: Partial<ProjectSummary> = {}): ProjectSummary {
    return {
        id: 'p1',
        width: 1920,
        height: 1080,
        savedAt: null,
        expiresAt: new Date(Date.now() + 5 * 3600_000 + 30 * 60_000).toISOString(),
        lastActivityAt: new Date().toISOString(),
        originalUrl: '/api/v1/assets/a1',
        editorUrl: '/proyek/p1',
        ...overrides,
    };
}
