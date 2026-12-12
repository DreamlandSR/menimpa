import type { EditorDocument } from '@/types/document';
import type { EditorStrings, HistoryState } from '@/types/editor';
import validMinimal from '../../../../tests/fixtures/document/valid-minimal.json';

/** Salinan ringkas lang/id/editor.php. */
export const editorStrings: EditorStrings = {
    title: 'Editor',
    back_home: 'Unggah gambar lain',
    canvas_label: 'Kanvas :width × :height',
    image_info: ':width × :height px',
    loading_image: 'Memuat gambar…',
    image_failed: 'Gambar gagal dimuat.',
    toolbar: {
        label: 'Alat editor',
        undo: 'Urungkan',
        undo_named: 'Urungkan: :action',
        redo: 'Ulangi',
        redo_named: 'Ulangi: :action',
        shortcut_undo: 'Ctrl+Z',
        shortcut_redo: 'Ctrl+Y',
        zoom_in: 'Perbesar',
        zoom_out: 'Perkecil',
        zoom_fit: 'Sesuaikan layar',
        zoom_actual: 'Ukuran asli',
        zoom_value: 'Zoom (%)',
        compare: 'Bandingkan',
        hold_original: 'Tahan: lihat asli',
        hold_original_hint: 'Tahan untuk melihat asli.',
    },
    compare: {
        slider: 'Pembatas (%)',
        before: 'Sebelum',
        after: 'Sesudah',
        showing_original: 'Menampilkan gambar asli',
    },
    view: { heading: 'Tampilan', center_x: 'Pusat X', center_y: 'Pusat Y' },
    panel: {
        label: 'Panel editor',
        open: 'Buka panel',
        close: 'Tutup panel',
        project: 'Proyek',
        history: 'Riwayat',
        history_steps: ':undo dapat diurungkan, :redo dapat diulangi.',
        history_current: 'Terakhir: :action',
        tools_soon: 'Segera.',
    },
    regions: {
        heading: 'Area teks',
        granularity: 'Tampilkan per',
        line: 'Baris',
        word: 'Kata',
        list_label: 'Daftar area teks',
        item: ':text (keyakinan :score%)',
        item_no_score: ':text',
        untitled: 'Area tanpa teks',
        select_all: 'Pilih semua',
        clear: 'Kosongkan pilihan',
        selected: ':count dari :total area dipilih',
        none_selected: 'Belum ada area dipilih.',
        detect: 'Deteksi teks',
        redetect: 'Deteksi ulang',
        not_detected: 'Belum dideteksi.',
        auto_off: 'Otomatis mati.',
        found: ':lines baris teks ditemukan.',
        empty: 'Tidak ada teks.',
        empty_hint: 'Tandai sendiri.',
        add_manual: 'Tambah area teks',
        item_block: 'Blok: :text',
        tools: 'Alat area',
        draw: 'Gambar area',
        draw_hint: 'Seret di kanvas.',
        add_center: 'Tambah di tengah',
        selected_heading: 'Area terpilih',
        selected_block: 'Blok gabungan',
        old_text: 'Isi teks lama',
        old_text_hint: 'Ketik manual.',
        save_text: 'Simpan teks',
        corners: 'Titik sudut (px)',
        corner_hint: 'Seret atau ketik.',
        corner_names: { tl: 'Kiri atas', tr: 'Kanan atas', br: 'Kanan bawah', bl: 'Kiri bawah' },
        corner_x: ':corner, X',
        corner_y: ':corner, Y',
        delete: 'Hapus area',
        merge: 'Gabung jadi blok',
        merge_hint: 'Gabungkan.',
        split: 'Pisah blok',
        words_readonly: 'Kata tidak dapat diubah.',
        notices: {
            added: 'Area ditambahkan.',
            saved: 'Area disimpan.',
            deleted: 'Area dihapus.',
            merged: 'Digabung.',
            splitted: 'Dipisah.',
        },
        canvas_hint: 'Klik kotak untuk memilih.',
        manual_badge: 'manual',
    },
    status: { saving: 'Menyimpan…', undone: 'Diurungkan: :action', redone: 'Diulangi: :action' },
    actions: { create: 'Gambar diunggah', 'label.move': 'Pindah label', unknown: 'Perubahan' },
    label_texts: { editan_parodi: 'Editan / Parodi', parodi: 'Parodi', edited: 'Edited' },
    errors: {
        revision_conflict: 'Diubah di tab lain.',
        nothing_to_undo: 'Tidak ada yang diurungkan.',
        nothing_to_redo: 'Tidak ada yang diulangi.',
        save_failed: 'Gagal disimpan.',
    },
};

export function makeDocument(opacity = 0.7): EditorDocument {
    const document = structuredClone(validMinimal) as EditorDocument;
    document.label.opacity = opacity;
    return document;
}

export function makeHistory(overrides: Partial<HistoryState> = {}): HistoryState {
    return {
        seq: 1,
        document: makeDocument(),
        action: 'create',
        undo: { available: false, action: null, steps: 0 },
        redo: { available: false, action: null, steps: 0 },
        ...overrides,
    };
}
