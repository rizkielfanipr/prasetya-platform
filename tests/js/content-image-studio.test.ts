import ContentImageStudio from '@/features/content/detail/ContentImageStudio.vue';
import type { ContentItem, ContentRevision, ItemImages } from '@/types/content';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

const inertia = vi.hoisted(() => ({ reload: vi.fn(), post: vi.fn() }));
vi.mock('@inertiajs/vue3', async (original) => ({ ...(await original<object>()), router: inertia }));

const item = { id: '01ITEM000000000000000000AA', title: 'Kenapa UMKM butuh website' } as ContentItem;
const revision = { id: '01REVISION000000000000000A' } as ContentRevision;

const images = (overrides: Partial<ItemImages> = {}): ItemImages => ({
    unavailableReason: null,
    backgroundUnavailableReason: null,
    templates: [
        {
            code: 'sorotan',
            label: 'Sorotan',
            description: 'Pesan utama.',
            background: 'REQUIRED',
            preview: '/images/content-templates/webworks/sorotan.png',
            slots: [
                { name: 'eyebrow', label: 'Label atas', kind: 'text', max: 24, required: true, items: null },
                { name: 'headline', label: 'Judul', kind: 'text', max: 60, required: true, items: null },
            ],
        },
        {
            code: 'langkah',
            label: 'Langkah',
            description: 'Poin bernomor.',
            background: 'NONE',
            preview: '/images/content-templates/webworks/langkah.png',
            slots: [
                { name: 'headline', label: 'Judul', kind: 'text', max: 44, required: true, items: null },
                { name: 'points', label: 'Poin', kind: 'list', max: 40, required: true, items: [3, 5] },
            ],
        },
    ],
    ctas: [],
    defaults: { headline: 'Kenapa UMKM butuh website', visualDirection: 'Meja kerja hangat' },
    candidatesPerRequest: 2,
    costPerRequestRupiah: 600,
    budget: { spentRupiah: 1200, limitRupiah: 50000 },
    provider: 'kelontong',
    current: null,
    ...overrides,
});

afterEach(() => vi.clearAllMocks());

describe('ContentImageStudio', () => {
    it('prefills the headline, shows the cost, and posts the template, text, and background choice', async () => {
        const wrapper = mount(ContentImageStudio, { props: { item, revision, images: images() } });

        expect((wrapper.get('#image-slot-headline').element as HTMLInputElement).value).toBe('Kenapa UMKM butuh website');
        expect(wrapper.get('[data-testid="image-cost"]').text()).toContain('2 kandidat');
        await wrapper.get('#image-slot-eyebrow').setValue('Edukasi');
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        expect(inertia.post).toHaveBeenCalledWith(
            `/content/items/${item.id}/images`,
            expect.objectContaining({ revision: revision.id, template: 'sorotan', with_background: true, visual_direction: 'Meja kerja hangat' }),
            expect.anything(),
        );
    });

    it('lets a template-only layout go when AI backgrounds are unavailable', async () => {
        const wrapper = mount(ContentImageStudio, {
            props: { item, revision, images: images({ backgroundUnavailableReason: 'Gambar AI belum diaktifkan.' }) },
        });

        expect(wrapper.get('form').text()).toContain('Gambar AI belum diaktifkan.');
        await wrapper.get('input[value="langkah"]').setValue(true);

        expect(wrapper.get('form').text()).not.toContain('Gambar AI belum diaktifkan.');
        expect(wrapper.get('[data-testid="image-cost"]').text()).toContain('tanpa biaya AI');
    });

    it('chooses a candidate with the revision it was shown on', async () => {
        const current = {
            id: '01GEN',
            status: 'SUCCEEDED' as const,
            template: 'sorotan',
            withBackground: true,
            costRupiah: 600,
            errorMessage: null,
            createdAt: '2026-11-29T05:00:00Z',
            finishedAt: null,
            candidates: [
                { id: 'C1', url: '/content/image-candidates/C1', position: 1, chosen: false },
                { id: 'C2', url: '/content/image-candidates/C2', position: 2, chosen: true },
            ],
        };
        const wrapper = mount(ContentImageStudio, { props: { item, revision, images: images({ current }) } });
        const buttons = wrapper.get('[data-testid="image-candidates"]').findAll('button');

        expect(buttons[1]?.text()).toBe('Dipakai');
        await buttons[0]?.trigger('click');
        await flushPromises();

        expect(inertia.post).toHaveBeenCalledWith('/content/image-candidates/C1/use', { revision: revision.id }, expect.anything());
    });
});
