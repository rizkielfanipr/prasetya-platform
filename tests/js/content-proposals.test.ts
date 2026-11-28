import ContentProposals from '@/features/content/ContentProposals.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

/** ADR-0019 §5: Hermes' text is untrusted. It is shown as words, never as markup, and an empty list renders nothing. */
describe('ContentProposals', () => {
    const proposal = {
        id: 'plan-1',
        brand: 'Prasetya Webworks',
        weekStart: '2026-12-07',
        weekEnd: '2026-12-13',
        objective: '<img src=x onerror="alert(1)">Edukasi',
        pending: 2,
        total: 3,
    };

    it('renders a proposal objective as plain text', () => {
        const wrapper = mount(ContentProposals, { props: { proposals: [proposal] } });

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.text()).toContain('<img src=x onerror="alert(1)">Edukasi');
        expect(wrapper.text()).toContain('Usulan Hermes (1)');
        expect(wrapper.text()).toContain('2 dari 3 menunggu');
    });

    it('shows nothing when no proposal waits', () => {
        const wrapper = mount(ContentProposals, { props: { proposals: [] } });

        expect(wrapper.find('[data-testid="hermes-proposals"]').exists()).toBe(false);
    });
});
