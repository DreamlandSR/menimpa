import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ImageUpload from '../ImageUpload.vue';
import { uploadStrings } from './fixtures';

const visit = vi.fn();
vi.mock('@inertiajs/vue3', () => ({ router: { visit: (...a: unknown[]) => visit(...a) } }));

const png = () => new File([new Uint8Array(10)], 'meme.png', { type: 'image/png' });

function dataTransfer(files: File[]): DataTransfer {
    return { files, types: ['Files'], items: [] } as unknown as DataTransfer;
}

enableAutoUnmount(afterEach); // pendengar paste di window tidak boleh bocor antar-test

let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
    visit.mockReset();
    fetchMock = vi.fn().mockResolvedValue({
        ok: true,
        status: 201,
        json: () => Promise.resolve({ project: { id: 'p1', editor_url: '/proyek/p1' }, timings: {} }),
    });
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

function mountUpload() {
    return mount(ImageUpload, { props: { strings: uploadStrings }, attachTo: document.body });
}

describe('ImageUpload', () => {
    it('tombol pilih membuka dialog berkas dengan filter jenis gambar', async () => {
        const wrapper = mountUpload();
        const input = wrapper.find<HTMLInputElement>('[data-testid="file-input"]');
        const click = vi.spyOn(input.element, 'click');

        await wrapper.find('button').trigger('click');

        expect(click).toHaveBeenCalled();
        expect(input.attributes('accept')).toBe('image/jpeg,image/png,image/webp');
    });

    it('seret-lepas mengunggah lalu membuka editor', async () => {
        const wrapper = mountUpload();
        const zone = wrapper.find('[data-testid="dropzone"]');

        await zone.trigger('dragenter', { dataTransfer: dataTransfer([png()]) });
        expect(wrapper.text()).toContain('Lepaskan untuk mengunggah');
        await zone.trigger('drop', { dataTransfer: dataTransfer([png()]) });
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/api/v1/projects');
        expect(init.body).toBeInstanceOf(FormData);
        expect((init.body as FormData).get('image')).toBeInstanceOf(File);
        expect(init.headers).not.toHaveProperty('Content-Type');
        expect(visit).toHaveBeenCalledWith('/proyek/p1');
    });

    it('Ctrl+V dengan gambar mengunggah; tanpa gambar memberi pesan', async () => {
        const wrapper = mountUpload();

        const empty = new Event('paste') as ClipboardEvent;
        Object.defineProperty(empty, 'clipboardData', { value: { items: [] } });
        window.dispatchEvent(empty);
        await flushPromises();
        expect(wrapper.find('[role="alert"]').text()).toBe('Clipboard kosong.');
        expect(fetchMock).not.toHaveBeenCalled();

        const withImage = new Event('paste') as ClipboardEvent;
        const f = png();
        Object.defineProperty(withImage, 'clipboardData', {
            value: { items: [{ kind: 'file', type: 'image/png', getAsFile: () => f }] },
        });
        window.dispatchEvent(withImage);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledOnce();
        expect(visit).toHaveBeenCalledWith('/proyek/p1');
    });

    it('tidak mengambil alih tempel di kolom teks', async () => {
        mountUpload();
        const field = document.createElement('input');
        document.body.appendChild(field);

        const event = new Event('paste', { bubbles: true }) as ClipboardEvent;
        Object.defineProperty(event, 'clipboardData', { value: { items: [] } });
        field.dispatchEvent(event);
        await flushPromises();

        expect(document.querySelector('[role="alert"]')).toBeNull();
    });

    it('menolak di browser berkas terlalu besar, jenis lain, atau lebih dari satu', async () => {
        const wrapper = mountUpload();
        const zone = wrapper.find('[data-testid="dropzone"]');
        const cases: Array<[File[], string]> = [
            [[new File([new Uint8Array(101)], 'besar.png', { type: 'image/png' })], 'Terlalu besar.'],
            [[new File(['x'], 'a.gif', { type: 'image/gif' })], 'Jenis tidak didukung.'],
            [[png(), png()], 'Satu saja.'],
        ];

        for (const [files, message] of cases) {
            await zone.trigger('drop', { dataTransfer: dataTransfer(files) });
            await flushPromises();
            expect(wrapper.find('[role="alert"]').text()).toBe(message);
        }
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('menampilkan pesan dari server dan mengembalikan fokus ke tombol', async () => {
        fetchMock.mockResolvedValue({
            ok: false,
            status: 422,
            json: () =>
                Promise.resolve({ error: { code: 'animated_image', message: 'Gambar bergerak tidak didukung.' } }),
        });
        const wrapper = mountUpload();

        await wrapper.find('[data-testid="dropzone"]').trigger('drop', { dataTransfer: dataTransfer([png()]) });
        await flushPromises();

        expect(wrapper.find('[role="alert"]').text()).toBe('Gambar bergerak tidak didukung.');
        expect(visit).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(wrapper.find('button').element);
        expect(wrapper.find('button').attributes('disabled')).toBeUndefined();
    });

    it('mengumumkan status saat mengunggah dan mencegah unggah ganda', async () => {
        let resolve: (v: unknown) => void = () => {};
        fetchMock.mockReturnValue(new Promise((r) => (resolve = r)));
        const wrapper = mountUpload();
        const zone = wrapper.find('[data-testid="dropzone"]');

        await zone.trigger('drop', { dataTransfer: dataTransfer([png()]) });
        expect(wrapper.find('[data-testid="upload-status"]').text()).toBe('Mengunggah…');
        expect(wrapper.find('button').attributes('disabled')).toBeDefined();
        await zone.trigger('drop', { dataTransfer: dataTransfer([png()]) });
        expect(fetchMock).toHaveBeenCalledOnce();

        resolve({ ok: true, status: 201, json: () => Promise.resolve({ project: { editor_url: '/proyek/p1' } }) });
        await flushPromises();
        expect(visit).toHaveBeenCalledOnce();
    });

    it('melepas pendengar tempel saat komponen dilepas', async () => {
        const wrapper = mountUpload();
        wrapper.unmount();

        const event = new Event('paste') as ClipboardEvent;
        Object.defineProperty(event, 'clipboardData', { value: { items: [] } });
        window.dispatchEvent(event);
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
    });
});
