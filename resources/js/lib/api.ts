/**
 * Pembungkus fetch untuk `/api/v1/*`: mengirim token CSRF Laravel (cookie XSRF-TOKEN → header X-XSRF-TOKEN)
 * dan mengubah respons galat `{ error: { code, message, fields? } }` menjadi ApiError.
 */

export type FieldErrors = Record<string, string[]>;

export class ApiError extends Error {
    constructor(
        public readonly status: number,
        public readonly code: string,
        message: string,
        public readonly fields: FieldErrors = {},
        /** Seluruh badan jawaban galat (mis. keadaan riwayat terbaru pada 409). */
        public readonly payload: unknown = null,
    ) {
        super(message);
        this.name = 'ApiError';
    }
}

const NETWORK_MESSAGE = 'Tidak dapat terhubung ke server. Pastikan Menimpa masih berjalan.';
const FALLBACK_MESSAGE = 'Permintaan gagal diproses.';

export function xsrfToken(cookie: string = document.cookie): string | null {
    const match = cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
    return match ? decodeURIComponent(match.slice('XSRF-TOKEN='.length)) : null;
}

type Method = 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE';

export interface RequestOptions {
    /** Membatalkan permintaan; AbortError diteruskan apa adanya (bukan ApiError). */
    signal?: AbortSignal;
}

export async function apiRequest<T = unknown>(
    method: Method,
    url: string,
    body?: unknown,
    options: RequestOptions = {},
): Promise<T | null> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };
    const token = xsrfToken();
    if (token) {
        headers['X-XSRF-TOKEN'] = token;
    }
    const isForm = body instanceof FormData;
    if (body !== undefined && !isForm) {
        headers['Content-Type'] = 'application/json'; // FormData: browser mengisi boundary multipart sendiri
    }

    let response: Response;
    try {
        response = await fetch(url, {
            method,
            headers,
            body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
            credentials: 'same-origin',
            signal: options.signal,
        });
    } catch (e) {
        if (options.signal?.aborted) {
            throw e;
        }
        throw new ApiError(0, 'network_error', NETWORK_MESSAGE);
    }

    if (response.status === 204) {
        return null;
    }

    const payload: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        const error = (payload as { error?: { code?: string; message?: string; fields?: FieldErrors } } | null)?.error;
        throw new ApiError(
            response.status,
            error?.code ?? 'http_error',
            error?.message ?? FALLBACK_MESSAGE,
            error?.fields ?? {},
            payload,
        );
    }

    return payload as T;
}
