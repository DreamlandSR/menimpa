import type { EditorDocument, LabelTextKey } from '@/types/document';

/** App\Services\Projects\HistoryState::toArray() */
export interface HistoryState {
    seq: number;
    document: EditorDocument;
    action: string | null;
    undo: { available: boolean; action: string | null; steps: number };
    redo: { available: boolean; action: string | null; steps: number };
}

/** lang/id/editor.php */
export interface EditorStrings {
    title: string;
    back_home: string;
    canvas_label: string;
    image_info: string;
    loading_image: string;
    image_failed: string;
    toolbar: {
        label: string;
        undo: string;
        undo_named: string;
        redo: string;
        redo_named: string;
        shortcut_undo: string;
        shortcut_redo: string;
        zoom_in: string;
        zoom_out: string;
        zoom_fit: string;
        zoom_actual: string;
        zoom_value: string;
        compare: string;
        hold_original: string;
        hold_original_hint: string;
    };
    compare: { slider: string; before: string; after: string; showing_original: string };
    view: { heading: string; center_x: string; center_y: string };
    panel: {
        label: string;
        open: string;
        close: string;
        project: string;
        history: string;
        history_steps: string;
        history_current: string;
        tools_soon: string;
    };
    status: { saving: string; undone: string; redone: string };
    actions: Record<string, string>;
    label_texts: Record<LabelTextKey, string>;
    errors: { revision_conflict: string; nothing_to_undo: string; nothing_to_redo: string; save_failed: string };
}

export type CompareMode = 'off' | 'slider';
