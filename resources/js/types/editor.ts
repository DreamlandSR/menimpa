import type { BrushTool } from '@/lib/brush';
import type { EraseMethod } from '@/lib/erase';
import type { MaskColor, MaskStyle } from '@/lib/mask';
import type { Point } from '@/lib/regions';
import type { EditorDocument, LabelTextKey, TextAlign } from '@/types/document';

/** Area teks yang digambar kanvas. */
export interface CanvasRegion {
    id: number;
    polygon: Point[];
    selected: boolean;
    kind?: 'line' | 'word' | 'block';
}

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
    regions: {
        heading: string;
        granularity: string;
        line: string;
        word: string;
        list_label: string;
        item: string;
        item_no_score: string;
        untitled: string;
        select_all: string;
        clear: string;
        selected: string;
        none_selected: string;
        detect: string;
        redetect: string;
        not_detected: string;
        auto_off: string;
        found: string;
        empty: string;
        empty_hint: string;
        add_manual: string;
        item_block: string;
        tools: string;
        draw: string;
        draw_hint: string;
        add_center: string;
        selected_heading: string;
        selected_block: string;
        old_text: string;
        old_text_hint: string;
        save_text: string;
        corners: string;
        corner_hint: string;
        corner_names: { tl: string; tr: string; br: string; bl: string };
        corner_x: string;
        corner_y: string;
        delete: string;
        merge: string;
        merge_hint: string;
        split: string;
        words_readonly: string;
        notices: { added: string; saved: string; deleted: string; merged: string; splitted: string };
        canvas_hint: string;
        manual_badge: string;
    };
    mask: {
        heading: string;
        show: string;
        show_hint: string;
        dilate: string;
        dilate_hint: string;
        color: string;
        colors: Record<MaskColor, string>;
        style: string;
        styles: Record<MaskStyle, string>;
        pick_first: string;
        building: string;
        ready: string;
        low_confidence: string;
        retry: string;
        settings_failed: string;
    };
    erase: {
        heading: string;
        method: string;
        methods: Record<EraseMethod, string>;
        method_hints: Record<EraseMethod, string>;
        per_area: string;
        area_method: string;
        flat_color: string;
        flat_auto: string;
        flat_pick: string;
        pick_first: string;
        erase_selected: string;
        all_method: string;
        erase_all: string;
        erasing: string;
        done: string;
        refining: string;
        refined: string;
        superseded: string;
        refine_failed: string;
    };
    layers: {
        heading: string;
        intro: string;
        pick_first: string;
        overwrite: string;
        reading: string;
        done: string;
        low_confidence: string;
        list: string;
        empty: string;
        untitled: string;
        fill: string;
        stroke: string;
        shadow: string;
        none: string;
        stroke_value: string;
        shadow_value: string;
        size: string;
        size_value: string;
        rotation: string;
        rotation_value: string;
        align: string;
        aligns: Record<TextAlign, string>;
        case: string;
        uppercase: string;
        normal: string;
        line_height: string;
        tracking: string;
        em_value: string;
        edit_soon: string;
    };
    brush: {
        heading: string;
        tool: string;
        tools: Record<BrushTool | 'off', string>;
        tool_hints: Record<BrushTool | 'off', string>;
        size: string;
        size_hint: string;
        canvas_hint: string;
        rect: string;
        rect_hint: string;
        rect_x: string;
        rect_y: string;
        rect_width: string;
        rect_height: string;
        rect_apply: string;
        pick_tool: string;
        loading: string;
        saving: string;
        saved: string;
        changed: string;
        unchanged: string;
        empty: string;
        rerun_method: string;
        rerun: string;
        rerunning: string;
        rerun_done: string;
        errors: {
            invalid_mask: string;
            too_large: string;
            wrong_size: string;
            save_failed: string;
            load_failed: string;
        };
    };
    status: { saving: string; undone: string; redone: string };
    actions: Record<string, string>;
    label_texts: Record<LabelTextKey, string>;
    errors: { revision_conflict: string; nothing_to_undo: string; nothing_to_redo: string; save_failed: string };
}

export type CompareMode = 'off' | 'slider';
