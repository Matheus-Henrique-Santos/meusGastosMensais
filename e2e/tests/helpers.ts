import { expect, type Locator, type Page } from '@playwright/test';

export const DEV_LOGIN = { username: 'Matheus', password: '123' };

/**
 * Where the screenshots go: e2e/screenshots or, with `dev.sh validate`, the local
 * report (SHOTS_DIR = validacao/<data>/screenshots).
 */
export const SHOTS_DIR = process.env.SHOTS_DIR ?? 'screenshots';

/** Full-page screenshot kept for review. */
export async function shot(page: Page, name: string): Promise<void> {
    await page.screenshot({ path: `${SHOTS_DIR}/${name}.png`, fullPage: true });
}

export async function signIn(page: Page, login = DEV_LOGIN.username, password = DEV_LOGIN.password): Promise<void> {
    await page.goto('/entrar');
    await page.getByLabel('E-mail ou usuário').fill(login);
    await page.getByLabel('Senha').fill(password);
    await page.getByRole('button', { name: 'Entrar' }).click();
    await expect(page).toHaveURL(/\/painel$/);
}

/** Picks the first option whose text contains `text` (child categories are indented with "›"). */
export async function selectByText(select: Locator, text: string): Promise<void> {
    const option = select.locator('option', { hasText: text }).first();
    await expect(option).toBeAttached();
    const value = await option.getAttribute('value');
    await select.selectOption(value ?? '');
}
