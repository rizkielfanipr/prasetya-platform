import { expect } from '@playwright/test';
import { expectNoAxeViolations, login, test, USERS } from './support';

// ADR-0019 §5: a Hermes weekly plan is only a proposal. A person turns an entry into a Draft, or rejects it, in Kalender.
test('review a Hermes proposal: accept one entry as a Draft, reject the other, and the proposal is done', async ({ page }) => {
    await login(page, USERS.admin);
    await page.goto('/content/calendar');

    const proposals = page.getByTestId('hermes-proposals');
    await expect(proposals.getByRole('heading', { name: 'Usulan Hermes (1)' })).toBeVisible();
    await expect(proposals).toContainText('2 dari 2 menunggu');
    await proposals.getByRole('button', { name: 'Tinjau usulan' }).click();

    const sheet = page.getByTestId('proposal-sheet');
    await expect(sheet.getByRole('heading', { name: 'Waktu muat dan pelanggan yang pergi' })).toBeVisible();
    await expect(sheet).toContainText('Alasan: Pertanyaan yang sering masuk lewat DM.');
    await expectNoAxeViolations(page);

    await sheet.getByRole('button', { name: 'Jadikan draft: Waktu muat dan pelanggan yang pergi' }).click();
    await expect(page.getByText('Draft "Waktu muat dan pelanggan yang pergi" dibuat dari usulan Hermes.')).toBeVisible();
    await expect(sheet).toContainText('Sudah jadi draft');

    await sheet.getByRole('button', { name: 'Tolak: Tiga cara cek kecepatan website sendiri' }).click();
    await expect(sheet).toContainText('Ditolak');
    await expect(sheet.getByRole('button', { name: /Jadikan draft/ })).toHaveCount(0);

    await sheet.getByRole('link', { name: 'Buka draft' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Waktu muat dan pelanggan yang pergi');

    await page.goto('/content/calendar');
    await expect(page.getByTestId('hermes-proposals')).toHaveCount(0);
});
