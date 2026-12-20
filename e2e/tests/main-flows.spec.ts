import { expect, test, type Page } from '@playwright/test';
import { DEV_LOGIN, SHOTS_DIR, expectAccessibleScreens, expectFocusedError, selectByText, shot, signIn } from './helpers';

/**
 * The main flows of Meus Gastos against the Docker stack, as the development user
 * (Matheus / 123, seeded with the demo books). Runs in order: later steps use the
 * account created by the first one.
 */
test.describe.configure({ mode: 'serial' });

test.afterAll(() => expectAccessibleScreens());

const ACCOUNT = `Conta E2E ${Date.now().toString().slice(-6)}`;
const OFX = '../tests/Fixtures/statements/extrato-xml.ofx';

test('the login page refuses a wrong password with a generic message', async ({ page }) => {
    await page.goto('/entrar');
    await shot(page, '01-login');

    await page.getByLabel('E-mail ou usuário').fill(DEV_LOGIN.username);
    await page.getByLabel('Senha').fill('errada');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expectFocusedError(page.getByLabel('E-mail ou usuário'), 'Usuário, e-mail ou senha incorretos.');
    await expect(page).toHaveURL(/\/entrar$/);
    await shot(page, '02-login-error');
});

test('Matheus signs in by user name and sees the dashboard with the demo books', async ({ page }) => {
    await signIn(page, 'matheus');

    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Olá, Matheus' })).toBeVisible();
    await expect(page.getByText('Moradia').first()).toBeVisible();
    await shot(page, '03-dashboard');
});

test('creates an account and records an expense, a transfer and an income', async ({ page }) => {
    await signIn(page);

    await page.goto('/contas');
    await page.getByRole('button', { name: 'Nova conta' }).click();
    const accountForm = page.getByRole('dialog');
    await accountForm.getByLabel('Nome').fill(ACCOUNT);
    await accountForm.getByLabel('Saldo inicial').fill('1.000,00');
    await shot(page, '04-account-form');
    await accountForm.getByRole('button', { name: 'Salvar' }).click();
    await expect(accountForm).toBeHidden();

    const card = page.locator('li', { hasText: ACCOUNT });
    await expect(card).toContainText('R$ 1.000,00');

    // Validation: an expense without amount is refused in the field.
    await page.goto('/lancamentos');
    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    let form = page.getByRole('dialog');
    await form.getByText('Despesa', { exact: true }).click();
    await form.getByLabel('Descrição').fill('Compra do mês (e2e)');
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expectFocusedError(form.locator('#transaction-amount'), /Informe o valor/);
    await shot(page, '05-transaction-validation');

    await form.getByLabel('Valor').fill('250,50');
    await selectByText(form.getByLabel('Conta'), ACCOUNT);
    await selectByText(form.getByLabel('Categoria'), 'Mercado');
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();
    await expect(page.getByText('Compra do mês (e2e)').first()).toBeVisible();

    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    form = page.getByRole('dialog');
    await form.getByText('Transferência', { exact: true }).click();
    await form.getByLabel('Descrição').fill('Guardar (e2e)');
    await form.getByLabel('Valor').fill('100,00');
    await selectByText(form.getByLabel('Sai de'), ACCOUNT);
    await selectByText(form.getByLabel('Entra em'), 'Poupança');
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();

    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    form = page.getByRole('dialog');
    await form.getByText('Receita', { exact: true }).click();
    await form.getByLabel('Descrição').fill('Freela (e2e)');
    await form.getByLabel('Valor').fill('49,50');
    await selectByText(form.getByLabel('Conta'), ACCOUNT);
    await selectByText(form.getByLabel('Categoria'), 'Freelance');
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();
    await shot(page, '06-transactions');

    // 1.000,00 - 250,50 - 100,00 + 49,50
    await page.goto('/contas');
    await expect(page.locator('li', { hasText: ACCOUNT })).toContainText('R$ 699,00');
    await shot(page, '07-accounts');
});

test('imports an OFX statement once and recognises it the second time', async ({ page }) => {
    await signIn(page);

    for (const round of [1, 2]) {
        await page.goto('/importar');
        await selectByText(page.getByLabel('Conta do extrato'), ACCOUNT);
        await page.locator('#import-file').setInputFiles(OFX);
        await page.getByRole('button', { name: 'Conferir lançamentos' }).click();
        await expect(page.getByText('Confira antes de importar')).toBeVisible();

        if (round === 1) {
            await shot(page, '08-import-preview');
            await page.getByRole('button', { name: 'Importar 2' }).click();
            await expect(page.getByText('2 lançamentos importados').first()).toBeVisible();
        } else {
            await expect(page.getByText('Já importado')).toHaveCount(2);
            await expect(page.getByRole('button', { name: 'Importar 0' })).toBeDisabled();
            await shot(page, '09-import-duplicates');
        }
    }
});

test('sets a budget, shows how much of it was spent and removes it', async ({ page }) => {
    await signIn(page);

    await page.goto('/orcamentos');
    const create = page.getByRole('button', { name: /Novo orçamento|Criar orçamento/ }).first();
    await create.click();
    const form = page.getByRole('dialog');
    const category = form.getByLabel('Categoria de despesa');
    // The demo books may already budget a category; pick one that is still free.
    const free = category.locator('option:not([disabled]):not([value=""])').first();
    const name = ((await free.textContent()) ?? '').replace(/^[\s›]+/, '').trim();
    await category.selectOption((await free.getAttribute('value')) ?? '');
    await form.getByLabel(/Quanto pretende gastar/).fill('300,00');
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();
    const line = page.locator(`li[data-budget="${name}"], li[data-budget$=" › ${name}"]`);
    await expect(line).toContainText('R$ 300,00');
    await shot(page, '10-budgets');

    // Removed again: the category is free for the next run on the same database.
    page.once('dialog', (dialog) => void dialog.accept());
    await line.getByRole('button', { name: /^Excluir / }).click();
    await expect(page.getByText('Orçamento excluído.')).toBeVisible();
    await expect(line).toHaveCount(0);
});

test('confirms a pending charge on the card invoice, on a phone too', async ({ page, browser }) => {
    const charge = `Assinatura ${Date.now().toString().slice(-6)} (e2e)`;
    await signIn(page);

    await page.goto('/lancamentos');
    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    const form = page.getByRole('dialog');
    await form.getByText('Despesa', { exact: true }).click();
    await form.getByLabel('Descrição').fill(charge);
    await form.getByLabel('Valor').fill('29,90');
    await selectByText(form.getByLabel('Conta'), 'Cartão Roxo');
    await form.getByLabel(/Já foi pago/).uncheck();
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();

    await page.goto('/contas');
    await page.locator('li', { hasText: 'Cartão Roxo' }).getByRole('link', { name: /fatura/i }).click();
    const confirm = page.getByRole('button', { name: `Confirmar a cobrança de ${charge}` });
    await expect(confirm).toBeVisible();
    await expect(page.locator('[data-pending]')).toContainText('fora do total até você confirmar');
    await shot(page, '24-card-invoice-pending');

    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const phone = await context.newPage();
    await signIn(phone);
    await phone.goto(page.url());
    await expect(phone.getByRole('button', { name: `Confirmar a cobrança de ${charge}` })).toBeVisible();
    const overflow = await phone.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, 'page scrolls sideways on a phone').toBeLessThanOrEqual(1);
    await shot(phone, '25-mobile-card-invoice-pending');
    await context.close();

    await confirm.click();
    await expect(confirm).toHaveCount(0);
});

test('the main screens open without errors', async ({ page }) => {
    await signIn(page);

    for (const [path, name] of [
        ['/categorias', '11-categories'],
        ['/regras', '12-rules'],
        ['/recorrencias', '13-recurring'],
        ['/metas', '14-goals'],
        ['/conexoes', '15-bank-connections'],
        ['/familia', '16-household'],
    ] as const) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(200);
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await shot(page, name);
    }
});

test('creates an API token on screen and uses it against the API', async ({ page, request }) => {
    await signIn(page);

    await page.goto('/perfil/tokens');
    await page.getByLabel('Nome', { exact: true }).fill('E2E');
    await page.getByLabel(/Ler contas e saldos/).check();
    await page.getByRole('button', { name: 'Criar token' }).click();

    const secret = (await page.locator('[x-ref="secret"]').textContent())?.trim() ?? '';
    expect(secret).toMatch(/^\d+\|mg_/);
    await shot(page, '17-api-token');

    const anonymous = await request.get('/api/v1/accounts', { headers: { Accept: 'application/json' } });
    expect(anonymous.status()).toBe(401);

    const accounts = await request.get('/api/v1/accounts', {
        headers: { Accept: 'application/json', Authorization: `Bearer ${secret}` },
    });
    expect(accounts.status()).toBe(200);
    const body = await accounts.json();
    expect(body.data.map((account: { name: string }) => account.name)).toContain(ACCOUNT);

    // The token was not given transactions:read.
    const transactions = await request.get('/api/v1/transactions', {
        headers: { Accept: 'application/json', Authorization: `Bearer ${secret}` },
    });
    expect(transactions.status()).toBe(403);
});

test('works on a phone screen and signs out', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const page = await context.newPage();

    await signIn(page);
    await shot(page, '18-mobile-dashboard');

    await page.goto('/lancamentos');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, 'page scrolls sideways on a phone').toBeLessThanOrEqual(1);

    // The row actions sit side by side under the entry, leaving the description its width.
    const row = page.locator('li', { hasText: 'Freela (e2e)' }).first();
    const edit = await row.getByRole('button', { name: 'Editar' }).boundingBox();
    const remove = await row.getByRole('button', { name: 'Excluir' }).boundingBox();
    expect(Math.abs((edit?.y ?? 0) - (remove?.y ?? 100)), 'actions stacked vertically').toBeLessThan(4);
    const description = row.getByText('Freela (e2e)');
    expect(await description.evaluate((el) => el.scrollWidth <= el.clientWidth), 'description truncated').toBe(true);
    await shot(page, '19-mobile-transactions');

    await page.getByRole('button', { name: 'Sair' }).first().click();
    await expect(page).toHaveURL(/\/entrar$/);
    await context.close();
});

async function fillLoan(page: Page, term: string): Promise<void> {
    await page.goto('/simulador');
    await page.getByLabel('Valor do empréstimo').fill('10.000,00');
    await page.getByLabel('Prazo (meses)').fill(term);
    await page.getByLabel('Juros ao mês (%)').fill('1,99');
    await page.getByLabel('Renda mensal').fill('5.000,00');
    await page.getByRole('button', { name: 'Simular' }).click();
}

test('simulates a 420-month loan and keeps the table header over the rows', async ({ page }) => {
    await signIn(page);
    await fillLoan(page, '420');

    await expect(page.getByText('R$ 10.000,00 em 420x a 1,99% a.m.')).toBeVisible();
    await expect(page.getByRole('region', { name: /Parcelas/ }).locator('tbody tr')).toHaveCount(420);
    await expect(page.getByLabel('Renda mensal')).toHaveAttribute('aria-describedby', 'loan-income-hint');
    await shot(page, '20-loan-simulator');

    // Scrolled to the end, the sticky header still sits on top of the rows.
    const table = page.getByRole('region', { name: /Parcelas/ });
    await table.scrollIntoViewIfNeeded();
    await table.evaluate((el) => el.scrollTo(0, el.scrollHeight));
    const header = await table.locator('thead').boundingBox();
    const box = await table.boundingBox();
    expect(Math.abs((header?.y ?? 0) - (box?.y ?? 100)), 'header stuck to the top of the table').toBeLessThan(2);
    await expect(table.locator('tbody tr').last()).toBeInViewport();
    await table.screenshot({ path: `${SHOTS_DIR}/21-loan-table-scrolled.png` });
});

test('takes the keyboard focus to the first error, and keeps it on the button without one', async ({ page }) => {
    await signIn(page);
    await page.goto('/simulador');

    // Refused: the focus goes to the field to fix, not back to the top of the page.
    const simulate = page.locator('form').getByRole('button', { name: 'Simular' });
    await simulate.focus();
    await page.keyboard.press('Enter');
    await expectFocusedError(page.getByLabel('Valor do empréstimo'), /Informe o valor do empréstimo\./);

    await page.getByLabel('Valor do empréstimo').fill('10.000,00');
    await page.getByLabel('Juros ao mês (%)').fill('1,99');

    // Accepted: the result shows up beside the form, so the next Tab goes into it.
    await simulate.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByText('R$ 10.000,00 em 12x a 1,99% a.m.')).toBeVisible();
    await expect(simulate).toBeFocused();
    await shot(page, '23-loan-keyboard-focus');
    await page.keyboard.press('Tab');
    await expect(page.getByRole('region', { name: /Parcelas/ })).toBeFocused();
});

test('brings the loan result into view and focus on a phone', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const page = await context.newPage();

    await signIn(page);
    await fillLoan(page, '24');

    const summary = page.getByRole('heading', { name: /R\$ 10\.000,00 em 24x a 1,99% a\.m\..*total de R\$/ });
    await expect(summary).toBeFocused();
    await expect(summary).toBeInViewport();

    // Money never breaks over two lines, and a fade says the table goes on to the right.
    const table = page.getByRole('region', { name: /Parcelas/ });
    const cell = table.locator('tbody tr').first().locator('td').nth(1);
    expect(await cell.evaluate((el) => el.getBoundingClientRect().height), 'installment on one line').toBeLessThan(45);
    await expect(page.locator('[data-scroll-hint]').last()).toBeVisible();
    await table.evaluate((el) => el.scrollTo({ left: el.scrollWidth }));
    await expect(page.locator('[data-scroll-hint]').last()).toBeHidden();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, 'page scrolls sideways on a phone').toBeLessThanOrEqual(1);
    await shot(page, '22-mobile-loan-simulator');

    // A second simulation moves to the new result again.
    await page.getByLabel('Prazo (meses)').fill('36');
    await page.getByRole('button', { name: 'Simular' }).click();
    const second = page.getByRole('heading', { name: /em 36x a 1,99% a\.m\./ });
    await expect(second).toBeFocused();
    await expect(second).toBeInViewport();
    await context.close();
});
