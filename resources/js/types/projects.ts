/** Ringkasan proyek (App\Http\Controllers\HomeController::summary). */
export interface ProjectSummary {
    id: string;
    width: number;
    height: number;
    savedAt: string | null;
    expiresAt: string | null;
    lastActivityAt: string;
    originalUrl: string | null;
    editorUrl: string;
}

/** lang/id/projects.php */
export interface ProjectStrings {
    list: {
        active_heading: string;
        saved_heading: string;
        active_hint: string;
        open: string;
        delete: string;
        thumbnail_alt: string;
        size: string;
        saved_on: string;
    };
    remaining: { label: string; soon: string; saved: string; hours: string; minutes: string };
    save: {
        button: string;
        unsave: string;
        dialog_title: string;
        dialog_body: string;
        consent: string;
        confirm: string;
        cancel: string;
        consent_required: string;
        saved: string;
        unsaved: string;
    };
    delete: { dialog_title: string; dialog_body: string; confirm: string; cancel: string; deleted: string };
    failed: string;
}

/** lang/id/settings.php */
export interface SettingsStrings {
    title: string;
    retention: { heading: string; body: string };
    detection: { heading: string; auto: string; hint: string; saved: string; failed: string };
    prune: {
        heading: string;
        body: string;
        check: string;
        checking: string;
        nothing: string;
        dialog_title: string;
        dialog_body: string;
        confirm: string;
        cancel: string;
        done: string;
        confirm_required: string;
        failed: string;
    };
    back_home: string;
}

export interface PruneSummary {
    projects: number;
    orphan_directories: number;
    files: number;
    bytes: number;
}
