import ThemeDialog from '@/features/content/brand/ThemeDialog.vue';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';

/**
 * ADR-0018: the dialog that replaced the pillar editor. What matters is what is absent (no share field) and that a
 * theme arrives filled in when it is opened on an existing one, including when it is switched off.
 */
afterEach(() => {
    // Each test mounts into the real body, so one dialog must not leak into the next.
    document.body.innerHTML = '';
});

async function openDialog(theme: { id: string; name: string; description: string | null; isActive: boolean } | null) {
    // Mirrors the page: the dialog stays mounted and `open` flips to true on click, which is what fills the form.
    const wrapper = mount(ThemeDialog, { props: { brandId: 'brand-1', theme, open: false }, attachTo: document.body });
    await wrapper.setProps({ open: true });
    await flushPromises();
    return wrapper;
}

describe('ThemeDialog', () => {
    it('offers no share or percentage field, because a theme is a label', async () => {
        await openDialog(null);
        const labels = [...document.body.querySelectorAll('label')].map((label) => label.textContent);
        expect(labels.some((text) => /target|persentase|share/i.test(text))).toBe(false);
        expect(labels.some((text) => text.includes('Nama'))).toBe(true);
    });

    it('fills an existing theme in, including one that is switched off', async () => {
        await openDialog({ id: 't1', name: 'Edukasi', description: 'Hal yang mengajari', isActive: false });
        expect(document.body.querySelector<HTMLInputElement>('input#theme-name')?.value).toBe('Edukasi');
        // Two nodes carry this id (the field wrapper and the control), so take the textarea itself.
        expect(document.body.querySelector<HTMLTextAreaElement>('textarea#theme-description')?.value).toBe('Hal yang mengajari');
    });

    it('opens empty when a new theme is being added', async () => {
        await openDialog(null);
        expect(document.body.querySelector<HTMLInputElement>('input#theme-name')?.value).toBe('');
    });
});
