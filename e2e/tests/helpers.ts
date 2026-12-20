import AxeBuilder from '@axe-core/playwright';
import { expect, type Locator, type Page } from '@playwright/test';

export const DEV_LOGIN = { username: 'Matheus', password: '123' };

/**
 * Where the screenshots go: e2e/screenshots or, with `dev.sh validate`, the local
 * report (SHOTS_DIR = validacao/<data>/screenshots).
 */
export const SHOTS_DIR = process.env.SHOTS_DIR ?? 'screenshots';

/**
 * Full-page screenshot kept for review. The screen is also checked for accessibility, in the
 * state it is in (errors on display included). `audit: false` is for screens of other
 * applications (Mailpit).
 */
export async function shot(page: Page, name: string, { audit = true } = {}): Promise<void> {
    await page.screenshot({ path: `${SHOTS_DIR}/${name}.png`, fullPage: true });
    if (audit) await auditAccessibility(page, name);
}

/** WCAG problems of the screens captured so far, in the order they were found. */
const accessibilityProblems: string[] = [];

/**
 * WCAG 2.1 A/AA violations that axe-core can detect: contrast, labels, landmarks, ARIA.
 * Only collected here: the flows depend on each other, so failing on the first screen
 * would hide the problems of all the next ones.
 */
async function auditAccessibility(page: Page, screen: string): Promise<void> {
    const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    for (const { id, impact, nodes } of violations) {
        for (const node of nodes) {
            accessibilityProblems.push(
                `${screen}: ${id} (${impact}) ${node.target.join(' ')}: ${node.any[0]?.message ?? node.failureSummary}`,
            );
        }
    }
}

/** Called once, after the flows of a file (afterAll). */
export function expectAccessibleScreens(): void {
    expect(accessibilityProblems.splice(0), 'accessibility problems on the captured screens').toEqual([]);
}

/** The field is marked as invalid, has the focus and announces this message. */
export async function expectFocusedError(field: Locator, message: string | RegExp): Promise<void> {
    await expect(field).toBeFocused();
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(field).toHaveAccessibleDescription(message);
}

/** The field is no longer marked, or announced, as having this error (a hint it has stays). */
export async function expectNoError(field: Locator, message: string | RegExp): Promise<void> {
    await expect(field).not.toHaveAttribute('aria-invalid', 'true');
    await expect(field).not.toHaveAccessibleDescription(message);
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
