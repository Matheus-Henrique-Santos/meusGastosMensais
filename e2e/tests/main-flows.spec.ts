import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { DEV_LOGIN, RECORDING, SHOTS_DIR, expectAccessibleScreens, expectFocusedError, expectNoError, openPhone, selectByText, shot, signIn, video } from './helpers';

/**
 * The main flows of Meus Gastos against the Docker stack, as the development user
 * (Matheus / 123, seeded with the demo books). Runs in order: later steps use the
 * account created by the first one.
 */
test.describe.configure({ mode: 'serial' });

test.afterAll(() => expectAccessibleScreens());

const ACCOUNT = `Conta E2E ${Date.now().toString().slice(-6)}`;
/** Where the stack delivers its e-mails; validate passes the port when it is not the default. */
const MAILPIT_URL = process.env.MAILPIT_URL ?? `http://localhost:${process.env.MAILPIT_PORT ?? '8045'}`;
const OFX = '../tests/Fixtures/statements/extrato-xml.ofx';

test('the login page refuses a wrong password with a generic message', video('login-recusado'), async ({ page }) => {
    await page.goto('/entrar');
    await shot(page, '01-login');

    await page.getByLabel('E-mail ou usuário').fill(DEV_LOGIN.username);
    await page.getByLabel('Senha').fill('errada');
    await page.getByRole('button', { name: 'Entrar' }).click();

    await expectFocusedError(page.getByLabel('E-mail ou usuário'), 'Usuário, e-mail ou senha incorretos.');
    await expect(page).toHaveURL(/\/entrar$/);
    await shot(page, '02-login-error');
});

test('Matheus signs in by user name and sees the dashboard with the demo books', video('login-e-painel'), async ({ page }) => {
    await signIn(page, 'matheus');

    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Olá, Matheus' })).toBeVisible();
    await expect(page.getByText('Moradia').first()).toBeVisible();
    await shot(page, '03-dashboard');
});

test('creates an account and records an expense, a transfer and an income', video('conta-nova-despesa-transferencia-e-receita'), async ({ page }) => {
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

    // The message goes away once the field is corrected, before the form is sent again.
    await form.getByLabel('Valor').fill('250,50');
    await form.getByLabel('Valor').press('Tab');
    await expectNoError(form.locator('#transaction-amount'), /Informe o valor/);
    await expect(form.getByText(/Informe o valor/)).toBeHidden();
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

test('imports an OFX statement once and recognises it the second time', video('importar-extrato-ofx'), async ({ page }) => {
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

test('sets a budget, shows how much of it was spent and removes it', video('orcamento-do-mes'), async ({ page }) => {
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

test('confirms a pending charge on the card invoice, on a phone too', video('cobranca-pendente-na-fatura'), async ({ page, browser }, info) => {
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

    const { page: phone, close: closePhone } = await openPhone(browser, info);
    await signIn(phone);
    await phone.goto(page.url());
    await expect(phone.getByRole('button', { name: `Confirmar a cobrança de ${charge}` })).toBeVisible();
    const overflow = await phone.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, 'page scrolls sideways on a phone').toBeLessThanOrEqual(1);
    const description = phone.locator('li', { hasText: charge }).getByText(charge);
    expect(await description.evaluate((el) => el.scrollWidth <= el.clientWidth), 'description truncated').toBe(true);
    await shot(phone, '25-mobile-card-invoice-pending');
    await closePhone();

    await confirm.click();
    await expect(confirm).toHaveCount(0);
});

test('an expense is marked as the payment of a card invoice, and taken back', video('pagamento-da-fatura'), async ({ page }) => {
    const payment = `Pix do cartão ${Date.now().toString().slice(-6)} (e2e)`;
    await signIn(page);

    await page.goto('/lancamentos');
    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    const form = page.getByRole('dialog');
    await form.getByText('Despesa', { exact: true }).click();
    await form.getByLabel('Descrição').fill(payment);
    await form.getByLabel('Valor').fill('12,34');
    await selectByText(form.getByLabel('Conta'), ACCOUNT);
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();

    await page.getByRole('button', { name: `Editar ${payment}` }).click();
    await form.getByRole('button', { name: 'É pagamento de fatura' }).click();
    await expect(form.getByText('Escolha o cartão.')).toBeVisible();
    await selectByText(form.getByLabel('Pagou a fatura de um cartão?'), 'Cartão Roxo');
    await expectNoError(form.getByLabel('Pagou a fatura de um cartão?'), 'Escolha o cartão.');
    await expect(form.getByText('Escolha o cartão.')).toBeHidden();
    await shot(page, '30-mark-card-payment');
    await form.getByRole('button', { name: 'É pagamento de fatura' }).click();
    await expect(page.getByText(`${payment} agora é pagamento de fatura`)).toBeVisible();

    // Both sides of the transfer: the account and the card.
    const edit = page.getByRole('button', { name: `Editar ${payment}` });
    await expect(edit).toHaveCount(2);
    await edit.first().click();
    await expect(form.getByText('Conta como pagamento da fatura de')).toContainText('Cartão Roxo');
    await shot(page, '31-unmark-card-payment');
    page.once('dialog', (dialog) => void dialog.accept());
    await form.getByRole('button', { name: 'Não é, voltar a ser despesa' }).click();
    await expect(page.getByText(`${payment} voltou a ser uma despesa`)).toBeVisible();
    await expect(edit).toHaveCount(1);
});

test('the payment of the card in the bank statement comes in as a transfer to the card, on a phone too', video('pagamento-da-fatura-pelo-extrato'), async ({ page, browser }, info) => {
    const suffix = Date.now().toString().slice(-6);
    const payment = `Pagamento fatura Cartão Roxo ${suffix}`;
    await signIn(page);

    // A purchase on the card two months ago: that invoice is closed and still owes it.
    const day = (offset: number) => new Date(Date.now() + offset * 86_400_000).toISOString().slice(0, 10);
    await page.goto('/lancamentos');
    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    const form = page.getByRole('dialog');
    await form.getByText('Despesa', { exact: true }).click();
    await form.getByLabel('Descrição').fill(`Loja antiga ${suffix} (e2e)`);
    await form.getByLabel('Valor').fill('23,45');
    await selectByText(form.getByLabel('Conta'), 'Cartão Roxo');
    await form.getByLabel('Data').fill(day(-60));
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();

    const statement = {
        name: `extrato-${suffix}.ofx`,
        mimeType: 'application/x-ofx',
        buffer: Buffer.from(`<?xml version="1.0" encoding="UTF-8"?>
<?OFX OFXHEADER="200" VERSION="220" SECURITY="NONE" OLDFILEUID="NONE" NEWFILEUID="NONE"?>
<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST>
<STMTTRN><TRNTYPE>DEBIT</TRNTYPE><DTPOSTED>${day(0).replaceAll('-', '')}</DTPOSTED><TRNAMT>-23.45</TRNAMT><FITID>E2E-${suffix}</FITID><NAME>${payment}</NAME></STMTTRN>
</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>
`),
    };
    const preview = async (on: Page) => {
        await on.goto('/importar');
        await selectByText(on.getByLabel('Conta do extrato'), ACCOUNT);
        await on.locator('#import-file').setInputFiles(statement);
        await on.getByRole('button', { name: 'Conferir lançamentos' }).click();
        await expect(on.locator('[data-card-payment]')).toHaveText(/^Fatura de Cartão Roxo/);
        await expect(on.locator('[data-payments-count]')).toHaveText('1 é pagamento de fatura e entra como transferência.');
    };

    // On a phone the description and the tag share the line without pushing the amount out.
    const { page: phone, close: closePhone } = await openPhone(browser, info);
    await signIn(phone);
    await preview(phone);
    const row = phone.locator('li', { hasText: payment });
    await expect(row.getByText('-R$ 23,45')).toBeInViewport();
    const overflow = await row.evaluate((el) => el.scrollWidth - el.clientWidth);
    expect(overflow, 'the line of the statement overflows on a phone').toBeLessThanOrEqual(1);
    const sideways = await phone.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(sideways, 'the import page scrolls sideways on a phone').toBeLessThanOrEqual(1);
    await shot(phone, '33-mobile-import-card-payment');
    await closePhone();

    await preview(page);
    await page.getByRole('button', { name: 'Importar 1' }).click();
    await expect(page.getByText('1 lançamento importado').first()).toBeVisible();
    await expect(page.getByText('(1 como pagamento de fatura, transferido para o cartão)').first()).toBeVisible();

    // One transfer, seen from the bank account and from the card, and not an expense.
    await page.goto('/lancamentos');
    await expect(page.getByRole('button', { name: `Editar ${payment}` })).toHaveCount(2);
    await page.getByRole('button', { name: `Editar ${payment}` }).first().click();
    await expect(form.getByText('Conta como pagamento da fatura de')).toContainText('Cartão Roxo');
});

test('a bank linked to the wrong account takes its entries to the right one', video('banco-religado-a-outra-conta'), async ({ page, browser }, info) => {
    const right = `Conta certa ${Date.now().toString().slice(-6)}`;
    await signIn(page);

    await page.goto('/contas');
    await page.getByRole('button', { name: 'Nova conta' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Nome').fill(right);
    await dialog.getByRole('button', { name: 'Salvar' }).click();
    await expect(dialog).toBeHidden();

    await page.goto('/conexoes');
    await page.getByRole('button', { name: 'Conectar Banco Demonstração' }).first().click();
    await expect(page.getByText('Banco Demonstração conectado.')).toBeVisible();
    // The newest connection comes first.
    const link = page.getByLabel('Conta que recebe Banco Demonstração · Conta corrente').first();
    await selectByText(link, ACCOUNT);
    await expect(page.getByText(`→ ${ACCOUNT}.`)).toBeVisible();

    // On a database where this already ran, the entries of that time are offered too.
    const keep = dialog.getByRole('button', { name: /^Deixar em/ });
    if (await keep.isVisible()) {
        await keep.click();
        await expect(dialog).toBeHidden();
    }

    await page.getByRole('button', { name: 'Sincronizar agora Banco Demonstração' }).first().click();
    await expect(async () => {
        await page.reload();
        await expect(page.locator('section', { hasText: 'Sincronizar agora' }).first().getByText(/lido até/)).toBeVisible({ timeout: 1_000 });
    }).toPass({ timeout: 60_000 });

    await selectByText(link, right);
    await expect(dialog.getByText('mova antes de sincronizar')).toBeVisible();
    await shot(page, '32-move-imported');
    await dialog.getByRole('button', { name: `Mover para ${right}` }).click();
    await expect(page.getByText(new RegExp(`lançamentos foram de ${ACCOUNT} para ${right}`))).toBeVisible();

    page.once('dialog', (confirmation) => void confirmation.accept());
    await page.getByRole('button', { name: 'Desconectar Banco Demonstração' }).first().click();
    await expect(page.getByText('Conexão encerrada.')).toBeVisible();

    // Closed, it folds under "N encerradas" and may leave the list: on a phone too.
    const { page: phone, close: closePhone } = await openPhone(browser, info);
    await signIn(phone);
    await phone.goto('/conexoes');
    const folded = phone.locator('[data-closed-connections]');
    await folded.locator('summary').click();
    const remove = folded.getByRole('button', { name: 'Remover da lista Banco Demonstração' });
    await expect(remove.first()).toBeVisible();
    const closed = await remove.count();
    const overflow = await phone.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, 'page scrolls sideways on a phone').toBeLessThanOrEqual(1);
    await shot(phone, '34-mobile-closed-connections');

    phone.once('dialog', (confirmation) => void confirmation.accept());
    await remove.first().click();
    await expect(phone.getByText('saiu da lista. Os lançamentos que vieram dela continuam nas suas contas.')).toBeVisible();
    await expect(remove).toHaveCount(closed - 1);
    await closePhone();
});

test('the main screens open without errors', video('demais-telas'), async ({ page }) => {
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

    // A 419 (session gone, or the page older than a deploy): Portuguese, not Livewire's English dialog.
    // Laravel 13 lets a same-origin request without a session through, so the answer is simulated.
    await page.goto('/categorias');
    let dialogs = 0;
    page.on('dialog', (dialog) => {
        dialogs += 1;
        void dialog.dismiss();
    });
    await page.route(/\/livewire[^/]*\/update/, (route) => route.fulfill({ status: 419, body: '' }));
    await page.getByRole('button', { name: 'Nova categoria' }).first().click();
    const expired = page.getByRole('alert').filter({ hasText: 'Esta página expirou.' });
    await expect(expired).toBeVisible();
    await expect(expired.getByRole('button', { name: 'Recarregar' })).toBeFocused();
    expect(dialogs, 'Livewire showed its own dialog for the 419').toBe(0);
    await shot(page, '16b-page-expired');
    await page.unroute(/\/livewire[^/]*\/update/);
    await expired.getByRole('button', { name: 'Recarregar' }).click();
    await expect(expired).toBeHidden();
});

test('creates an API token on screen and uses it against the API', video('token-da-api'), async ({ page, request }) => {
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

/** Waits for the queue worker to deliver an e-mail and returns its HTML. */
async function mailHtml(request: APIRequestContext, query: string): Promise<string> {
    let id = '';
    await expect
        .poll(
            async () => {
                const inbox = await request.get(`${MAILPIT_URL}/api/v1/search`, { params: { query } });
                const { messages } = (await inbox.json()) as { messages: { ID: string }[] };
                id = messages[0]?.ID ?? '';
                return id;
            },
            { message: `e-mail in Mailpit: ${query}`, timeout: 30_000 },
        )
        .not.toBe('');
    return ((await (await request.get(`${MAILPIT_URL}/api/v1/message/${id}`)).json()) as { HTML: string }).HTML;
}

test('a forgotten password, and a change that signs out the other browser', video('esqueci-e-trocar-senha'), async ({ page, request, browser }) => {
    const stamp = Date.now().toString().slice(-6);
    const email = `senha${stamp}@example.com`;
    await page.goto('/cadastro');
    await page.getByLabel('Nome').fill('Pessoa Esquecida');
    await page.getByLabel('E-mail').fill(email);
    await page.getByLabel('Senha', { exact: true }).fill('senha-antiga-1');
    await page.getByLabel('Confirme a senha').fill('senha-antiga-1');
    await page.getByRole('button', { name: /Criar/ }).click();
    await expect(page).toHaveURL(/\/painel$/);

    // Another browser of the same person, signed in with the old password.
    const other = await browser.newContext({ locale: 'pt-BR' });
    const otherPage = await other.newPage();
    await signIn(otherPage, email, 'senha-antiga-1');
    await page.getByRole('button', { name: 'Sair' }).click();

    // The answer is the same for an e-mail without an account.
    await page.goto('/entrar');
    await page.getByRole('link', { name: 'Esqueci minha senha' }).click();
    for (const address of [`ninguem${stamp}@example.com`, email]) {
        await page.getByLabel('E-mail').fill(address);
        await page.getByRole('button', { name: 'Enviar link' }).click();
        await expect(page.getByRole('status')).toContainText('Se houver uma conta com este e-mail');
        await expect(page.getByLabel('E-mail')).toHaveValue('');
    }
    await shot(page, '26-forgot-password');

    const html = await mailHtml(request, `to:"${email}" subject:"nova senha"`);
    const link = html.match(/href="([^"]*\/redefinir-senha\/[^"]+)"/)?.[1];
    expect(link, 'reset link in the e-mail').toBeTruthy();
    const reset = new URL(link!.replaceAll('&amp;', '&'));

    await page.goto(reset.pathname + reset.search);
    await expect(page.getByLabel('E-mail')).toHaveValue(email);
    await page.getByLabel('Nova senha', { exact: true }).fill('curta');
    await page.getByLabel('Confirme a nova senha').fill('curta');
    await page.getByRole('button', { name: 'Salvar nova senha' }).click();
    await expectFocusedError(page.getByLabel('Nova senha', { exact: true }), /pelo menos 8 caracteres/);
    await shot(page, '27-reset-password-error');
    await page.getByLabel('Nova senha', { exact: true }).fill('senha-nova-2');
    await page.getByLabel('Confirme a nova senha').fill('senha-nova-2');
    await page.getByRole('button', { name: 'Salvar nova senha' }).click();
    await expect(page.getByRole('status')).toContainText('Senha alterada. Entre com a nova senha.');
    await shot(page, '28-password-reset');

    await otherPage.goto('/painel');
    await expect(otherPage).toHaveURL(/\/entrar$/);
    await signIn(otherPage, email, 'senha-nova-2');

    // Signed in: the change keeps this browser and drops the other one.
    await signIn(page, email, 'senha-nova-2');
    await page.getByRole('link', { name: 'Trocar senha' }).click();
    const change = async (current: string): Promise<void> => {
        await page.getByLabel('Senha atual').fill(current);
        await page.getByLabel('Nova senha', { exact: true }).fill('senha-final-3');
        await page.getByLabel('Confirme a nova senha').fill('senha-final-3');
        await page.getByRole('button', { name: 'Trocar senha' }).click();
    };
    await change('senha-antiga-1');
    await expectFocusedError(page.getByLabel('Senha atual'), 'A senha atual não confere.');
    await shot(page, '29-change-password-error');
    await change('senha-nova-2');
    await expect(page.getByRole('status')).toContainText('Senha alterada.');
    await page.goto('/painel');
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Pessoa');
    await otherPage.goto('/painel');
    await expect(otherPage).toHaveURL(/\/entrar$/);
    await mailHtml(request, `to:"${email}" subject:"alterada"`);
    await other.close();
});

test('works on a phone screen and signs out', video('uso-no-celular'), async ({ browser }, info) => {
    const { page, close } = await openPhone(browser, info);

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
    await close();
});

async function fillLoan(page: Page, term: string): Promise<void> {
    await page.goto('/simulador');
    await page.getByLabel('Valor do empréstimo').fill('10.000,00');
    await page.getByLabel('Prazo (meses)').fill(term);
    await page.getByLabel('Juros ao mês (%)').fill('1,99');
    await page.getByLabel('Renda mensal').fill('5.000,00');
    await page.getByRole('button', { name: 'Simular' }).click();
}

test('simulates a 420-month loan and keeps the table header over the rows', video('simulador-de-emprestimo'), async ({ page }) => {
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
    if (!RECORDING) await table.screenshot({ path: `${SHOTS_DIR}/21-loan-table-scrolled.png` });
});

test('takes the keyboard focus to the first error, and keeps it on the button without one', video('simulador-so-com-o-teclado'), async ({ page }) => {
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

test('brings the loan result into view and focus on a phone', video('simulador-no-celular'), async ({ browser }, info) => {
    const { page, close } = await openPhone(browser, info);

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
    await close();
});
