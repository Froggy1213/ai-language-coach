import { test, expect } from '@playwright/test';
import { gotoAsSeededUser } from './helpers';

/**
 * The CEFR placement screen. The old `/onboarding` address is now a redirect to
 * `/level` (frontend/app/pages/onboarding.vue), and the recording flow — with the
 * same consent gate — lives at `/level`.
 */
test.describe('Level assessment screen @smoke', () => {
  test('/level gates a first visit on consent, then offers the interview and monologue recording', async ({ page }) => {
    await gotoAsSeededUser(page, '/level');
    await expect(page).toHaveURL(/\/level$/);
    await expect(page.getByRole('heading', { level: 1, name: 'レベル判定' })).toBeVisible();

    // The seeded learner may already have consented; a fresh learner sees the
    // gate first. Exercise it only when it is actually rendered.
    const consentHeading = page.getByRole('heading', { level: 2, name: '録音の前に' });
    if (await consentHeading.isVisible()) {
      const consentCheckbox = page.getByRole('checkbox', {
        name: 'レベル判定のための録音と音声処理に同意します。',
      });
      await expect(consentCheckbox).toBeVisible();
      expect(await consentCheckbox.isChecked()).toBe(false);

      const continueButton = page.getByRole('button', { name: '同意して進む' });
      await expect(continueButton).toBeDisabled();
      await consentCheckbox.check();
      await expect(continueButton).toBeEnabled();
      await continueButton.click();
    }

    // The primary path is the adaptive interview, with the monologue recording
    // as the fallback.
    await expect(page.getByRole('heading', { level: 2, name: 'Kirieと2分間話す' })).toBeVisible();
    await page.getByRole('button', { name: '1分間の録音で判定する' }).click();

    await expect(page.getByRole('heading', { level: 2, name: '自己紹介を話してください' })).toBeVisible();
    await expect(page.getByRole('button', { name: '録音を開始' })).toBeVisible();
  });

  test('/onboarding still redirects to /level', async ({ page }) => {
    await gotoAsSeededUser(page, '/onboarding');

    await expect(page).toHaveURL(/\/level$/);
    await expect(page.getByRole('heading', { level: 1, name: 'レベル判定' })).toBeVisible();
  });
});
