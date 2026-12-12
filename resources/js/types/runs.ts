/** Bentuk run dari App\Runs\RunPresenter (GET /api/v1/runs/{run}). */
export type RunStatus = 'queued' | 'running' | 'done' | 'failed' | 'cancelled' | 'superseded';

export type RunType =
    | 'detect'
    | 'mask'
    | 'erase'
    | 'refine'
    | 'erase_mask'
    | 'style'
    | 'font_match'
    | 'render'
    | 'export'
    | 'ai_fix'
    | 'ai_rank'
    | 'ai_ideas';

export interface Run<R = Record<string, unknown>> {
    id: string;
    project_id: string;
    type: RunType;
    status: RunStatus;
    progress: number;
    result: R | null;
    error: { code: string; message: string } | null;
    timings: Record<string, number>;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
}

export const TERMINAL_STATUSES: readonly RunStatus[] = ['done', 'failed', 'cancelled', 'superseded'];

export function isTerminal(status: RunStatus): boolean {
    return TERMINAL_STATUSES.includes(status);
}

/** lang/id/runs.php */
export interface RunStrings {
    type: Record<RunType, string>;
    status: Record<RunStatus, string>;
    queued_hint: string;
    cancel: string;
    errors: Record<string, string>;
}
