/** Bentuk laporan dari App\Services\Status\SystemStatus::report(). */
export interface ModelReport {
    name: string;
    optional: boolean;
    state: string;
    loaded: boolean;
}

export type VisionReport =
    | { reachable: false; error: string }
    | {
          reachable: true;
          error: string | null;
          token_ok: boolean;
          latency_ms: number;
          version: string;
          python: string;
          models: ModelReport[];
          models_ready: boolean;
          manifest_error: string | null;
          provider: { configured: string; available: string[]; active: string[] };
      };

export interface QueueReport {
    connection: string;
    driver: string;
    jobs: {
        pending: number;
        reserved: number;
        by_queue: Record<string, number>;
        oldest_pending_seconds: number | null;
        stalled: boolean;
        stalled_after_seconds: number;
    } | null;
    failed_jobs: number | null;
    runs: { queued: number; running: number; failed_24h: number; done_24h: number };
    last_run: { type: string; finished_at: string | null; total_ms: number | null } | null;
}

export interface StatusReport {
    checked_at: string;
    vision: VisionReport;
    queue: QueueReport;
    php: {
        version: string;
        upload_max_filesize: string;
        post_max_size: string;
        required_bytes: number;
        upload_ok: boolean;
        opcache: boolean;
    };
    ninerouter: { enabled: boolean };
}

/** lang/id/status.php */
export interface StatusStrings {
    title: string;
    intro: string;
    refresh: string;
    refreshing: string;
    refreshed: string;
    refresh_failed: string;
    checked_at: string;
    back_home: string;
    ok: string;
    warning: string;
    error: string;
    yes: string;
    no: string;
    none: string;
    vision: {
        heading: string;
        reachable: string;
        unreachable: Record<string, string>;
        token_bad: string;
        version: string;
        python: string;
    };
    models: {
        heading: string;
        ready: string;
        not_ready: string;
        empty: string;
        name: string;
        state: string;
        loaded: string;
        optional: string;
        states: Record<string, string>;
    };
    provider: {
        heading: string;
        configured: string;
        active: string;
        available: string;
        fallback: string;
        missing: string;
    };
    queue: {
        heading: string;
        driver: string;
        pending: string;
        reserved: string;
        oldest: string;
        seconds: string;
        stalled: string;
        failed_jobs: string;
        runs_active: string;
        runs_failed: string;
        runs_done: string;
        last_run: string;
        last_run_value: string;
        not_database: string;
    };
    php: {
        heading: string;
        version: string;
        upload: string;
        upload_low: string;
        opcache: string;
        opcache_off: string;
    };
    ninerouter: { heading: string; disabled: string; enabled: string };
    /** lang/id/runs.php `type` */
    run_types: Record<string, string>;
}
