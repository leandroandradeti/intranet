const { test: base, expect } = require('@playwright/test');

const test = base.extend({
  authenticatedPage: async ({ page }, use) => {
    const username = process.env.QA_USER;
    const password = process.env.QA_PASSWORD;

    if (!username || !password) {
      throw new Error('Defina QA_USER e QA_PASSWORD para executar testes autenticados.');
    }

    await page.goto('intranet_login.php');
    await page.waitForLoadState('domcontentloaded');
    if (!(await page.locator('input[name="login"]').count())) {
      throw new Error(`Página de login inesperada: URL=${page.url()} TITLE=${await page.title()}`);
    }
    await page.locator('input[name="login"]').fill(username);
    await page.locator('input[name="password"]').fill(password);
    await page.getByRole('button', { name: 'Entrar' }).click();
    await expect(page).toHaveURL(/(?:dashboard_intranet|index)\.php/);
    await expect(page.locator('#gradeSistemas')).toBeVisible();
    await use(page);
  },
});

module.exports = { test, expect };
