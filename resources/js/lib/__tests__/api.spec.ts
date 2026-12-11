import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, apiRequest, xsrfToken } from '../api';

function mockFetch(response: Partial<Response> & { status: number; jsonBody?: unknown }) {
    const fn = vi.fn().mockResolvedValue({
        ok: response.status >= 200 && response.status < 300,
        status: response.status,
        json: () => Promise.resolve(response.jsonBody),
    });
    vi.stubGlobal('fetch', fn);
    return fn;
}

afterEach(() => {
    vi.unstubAllGlobals();
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT';
});

describe('apiRequest', () => {
    it('mengirim token CSRF dari cookie dan body JSON', async () => {
        document.cookie = 'XSRF-TOKEN=abc%3D%3D';
        const fetchMock = mockFetch({ status: 204 });

        const result = await apiRequest('POST', '/api/v1/terms/accept', { version: 1, agree: true });

        expect(result).toBeNull();
        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/terms/accept');
        expect(init.headers).toMatchObject({
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': 'abc==',
        });
        expect(init.body).toBe('{"version":1,"agree":true}');
        expect(init.credentials).toBe('same-origin');
    });

    it('mengirim FormData apa adanya tanpa Content-Type (boundary diisi browser)', async () => {
        const fetchMock = mockFetch({ status: 201, jsonBody: { ok: true } });
        const form = new FormData();
        form.append('image', new File(['x'], 'a.png', { type: 'image/png' }));

        await apiRequest('POST', '/api/v1/projects', form);

        const [, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(init.body).toBe(form);
        expect(init.headers).not.toHaveProperty('Content-Type');
    });

    it('mengembalikan JSON untuk respons sukses', async () => {
        mockFetch({ status: 200, jsonBody: { ok: true } });

        await expect(apiRequest('GET', '/api/v1/x')).resolves.toEqual({ ok: true });
    });

    it('mengubah galat standar menjadi ApiError', async () => {
        mockFetch({
            status: 422,
            jsonBody: { error: { code: 'validation_failed', message: 'Centang dulu.', fields: { agree: ['x'] } } },
        });

        const error = await apiRequest('POST', '/api/v1/x', {}).catch((e: unknown) => e);

        expect(error).toBeInstanceOf(ApiError);
        expect(error).toMatchObject({
            status: 422,
            code: 'validation_failed',
            message: 'Centang dulu.',
            fields: { agree: ['x'] },
        });
    });

    it('memberi pesan bawaan bila respons galat bukan JSON', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({ ok: false, status: 500, json: () => Promise.reject(new Error('html')) }),
        );

        await expect(apiRequest('GET', '/api/v1/x')).rejects.toMatchObject({ status: 500, code: 'http_error' });
    });

    it('melaporkan galat jaringan', async () => {
        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));

        await expect(apiRequest('GET', '/api/v1/x')).rejects.toMatchObject({ status: 0, code: 'network_error' });
    });
});

describe('xsrfToken', () => {
    it('membaca cookie XSRF-TOKEN', () => {
        expect(xsrfToken('a=1; XSRF-TOKEN=t%2Bk; b=2')).toBe('t+k');
        expect(xsrfToken('a=1')).toBeNull();
    });
});
