import { expect } from '@playwright/test';
import { expectNoAxeViolations, login, openContent, openDetailSurface, test, USERS } from './support';

// ADR-0019 §5 (phase 3b): Hermes' draft on an accepted item says so, and the first save by a person takes the item over.
test('a Hermes draft is labelled, and saving as a person hands the item over', async ({ page }) => {
    await login(page, USERS.admin);
    await openContent(page, 'Checklist sebelum website diluncurkan');

    const note = page.getByTestId('hermes-draft-note');
    await expect(note).toContainText('Draf ini ditulis Hermes atas nama');
    await expectNoAxeViolations(page);

    const history = await openDetailSurface(page, 'Riwayat');
    await expect(history).toContainText('lewat Hermes');
    await page.keyboard.press('Escape');

    await page.getByLabel('Caption *').fill('Sebelum website tayang, saya cek sendiri lima hal ini.');
    await page.getByTestId('save-content').click();
    await expect(page.getByText(/Revisi \d+ disimpan/)).toBeVisible();
    await expect(note).toHaveCount(0);
});
