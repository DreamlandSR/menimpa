import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import ConfirmDialog from '../ConfirmDialog.vue';

enableAutoUnmount(afterEach);

function mountDialog(open = false) {
    return mount(ConfirmDialog, {
        props: { open, title: 'Hapus?', confirmLabel: 'Ya', cancelLabel: 'Batal' },
        slots: { default: '<p>Isi</p>' },
        attachTo: document.body,
    });
}

describe('ConfirmDialog', () => {
    it('membuka, memberi nama dari judul, dan memfokuskan tombol batal', async () => {
        const opener = document.createElement('button');
        document.body.appendChild(opener);
        opener.focus();
        const wrapper = mountDialog();

        await wrapper.setProps({ open: true });
        await nextTick();

        const dialog = wrapper.find('dialog');
        expect(dialog.attributes('open')).toBeDefined();
        expect(document.getElementById(dialog.attributes('aria-labelledby')!)?.textContent).toBe('Hapus?');
        expect(document.activeElement?.textContent?.trim()).toBe('Batal');

        await wrapper.setProps({ open: false });
        expect(dialog.attributes('open')).toBeUndefined();
        expect(document.activeElement).toBe(opener);
    });

    it('memancarkan confirm, cancel, dan cancel lewat Esc', async () => {
        const wrapper = mountDialog(true);

        await wrapper.find('form').trigger('submit');
        await wrapper.find('button[type="button"]').trigger('click');
        await wrapper.find('dialog').trigger('cancel');

        expect(wrapper.emitted('confirm')).toHaveLength(1);
        expect(wrapper.emitted('cancel')).toHaveLength(2);
    });

    it('tidak bisa ditutup Esc saat sedang memproses', async () => {
        const wrapper = mountDialog(true);
        await wrapper.setProps({ busy: true });

        await wrapper.find('dialog').trigger('cancel');

        expect(wrapper.emitted('cancel')).toBeUndefined();
        expect(wrapper.find('[data-testid="dialog-confirm"]').attributes('disabled')).toBeDefined();
    });
});
