import ContentComposition from '@/features/content/ContentComposition.vue';
import { linesToList } from '@/lib/content';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

describe('linesToList', () => {
    it('keeps one trimmed entry per non-blank line', () => {
        expect(linesToList(' murah \n\n termurah\n')).toEqual(['murah', 'termurah']);
    });
});

describe('ContentComposition', () => {
    it('states each theme as a count and its share of the week in text', () => {
        const wrapper = mount(ContentComposition, {
            props: {
                entries: [
                    {
                        brand: { code: 'WEBWORKS', name: 'Prasetya Webworks' },
                        total: 4,
                        unassigned: 1,
                        themes: [
                            { id: 'a', name: 'Edukasi', count: 2 },
                            { id: 'b', name: 'Promo', count: 1 },
                        ],
                    },
                ],
            },
        });

        // The separator is a drawn dot with a comma for screen readers.
        expect(wrapper.get('[data-testid="composition-Edukasi"]').text()).toContain('2, 50%');
        expect(wrapper.get('[data-testid="composition-Promo"]').text()).toContain('1, 25%');
        expect(wrapper.text()).toContain('(4 konten, 1 tanpa tema)');
    });
});

describe('ContentComposition for labels', () => {
    it('draws no target marker: a theme is a label, never a share to hit (ADR-0018)', () => {
        const wrapper = mount(ContentComposition, {
            props: {
                entries: [
                    {
                        brand: { code: 'WEBWORKS', name: 'Prasetya Webworks' },
                        total: 2,
                        unassigned: 0,
                        themes: [{ id: 'a', name: 'Baru', count: 2 }],
                    },
                ],
            },
        });

        expect(wrapper.get('[data-testid="composition-Baru"]').text()).not.toContain('target');
        expect(wrapper.html()).not.toContain('targetShare');
    });
});
