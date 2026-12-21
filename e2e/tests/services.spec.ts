import { execFileSync } from 'node:child_process';
import { expect, test, type APIRequestContext } from '@playwright/test';
import { expectAccessibleScreens, shot, signIn, video } from './helpers';

/**
 * Meus Gastos plugged into the real notifica-api (CI job "Ecosystem e2e",
 * compose.eco.yaml, ALERTS_DRIVER=notifica-api): a blown budget becomes a message
 * in the service, delivered to notifica-api's own Mailpit, and a retry of the
 * queued notification does not send it twice.
 * Skipped unless ECO=1, so the plain e2e job keeps its own stack.
 */
test.skip(process.env.ECO !== '1', 'needs notifica-api (ECO=1, compose.eco.yaml)');
test.describe.configure({ mode: 'serial' });

test.afterAll(() => expectAccessibleScreens());

const NOTIFICA = process.env.NOTIFICA_URL ?? 'http://127.0.0.1:8090';
const NOTIFICA_KEY = process.env.NOTIFICA_KEY ?? 'nt_dev_matheus_123';
const NOTIFICA_MAILPIT = process.env.NOTIFICA_MAILPIT_URL ?? 'http://127.0.0.1:8095';
const OWN_MAILPIT = process.env.MAILPIT_URL ?? 'http://127.0.0.1:8045';
const COMPOSE = ['compose', '-f', '../compose.yaml', '-f', '../compose.eco.yaml'];
const INBOX = 'matheus@meusgastos.test';

type Mail = { ID: string; Subject: string; To: { Address: string }[] };

async function mailsTo(request: APIRequestContext, mailpit: string, subject: string): Promise<Mail[]> {
    const inbox = await request.get(`${mailpit}/api/v1/messages`, { params: { limit: '200' } });
    expect(inbox.status()).toBe(200);
    return ((await inbox.json()) as { messages: Mail[] }).messages
        .filter((mail) => mail.Subject === subject && mail.To.some((to) => to.Address === INBOX));
}

let headline = '';

test('a blown budget reaches Matheus through notifica-api', video('aviso-de-orcamento-estourado'), async ({ page, request }) => {
    await signIn(page);

    // A small budget on a category nobody budgeted yet this month…
    await page.goto('/orcamentos');
    await page.getByRole('button', { name: /Novo orçamento|Criar orçamento/ }).first().click();
    let form = page.getByRole('dialog');
    const category = form.getByLabel('Categoria de despesa');
    // The last one: main-flows budgets (and frees again) the first, whose own alert would
    // reach the same inbox with the same subject.
    const free = category.locator('option:not([disabled]):not([value=""])').last();
    const categoryId = (await free.getAttribute('value')) ?? '';
    const categoryName = ((await free.textContent()) ?? '').replace(/[\s ›]+/g, ' ').trim();
    expect(categoryId).not.toBe('');
    await category.selectOption(categoryId);
    await form.getByLabel(/Quanto pretende gastar/).fill('10,00');
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();

    // …and an expense that goes past it.
    await page.goto('/lancamentos');
    await page.getByRole('button', { name: 'Novo lançamento' }).first().click();
    form = page.getByRole('dialog');
    await form.getByText('Despesa', { exact: true }).click();
    await form.getByLabel('Descrição').fill('Estouro do orçamento (eco)');
    await form.getByLabel('Valor').fill('15,00');
    const account = form.getByLabel('Conta').locator('option:not([value=""])').first();
    await form.getByLabel('Conta').selectOption((await account.getAttribute('value')) ?? '');
    await form.getByLabel('Categoria').selectOption(categoryId);
    await form.getByRole('button', { name: 'Salvar' }).click();
    await expect(form).toBeHidden();

    // The e-mail lands in notifica-api's Mailpit, not in Meus Gastos' own.
    let mail: Mail | undefined;
    await expect(async () => {
        const inbox = await request.get(`${NOTIFICA_MAILPIT}/api/v1/messages`, { params: { limit: '200' } });
        mail = ((await inbox.json()) as { messages: Mail[] }).messages.find(
            (message) => message.To.some((to) => to.Address === INBOX)
                && message.Subject.includes(categoryName)
                && message.Subject.includes('estourado'),
        );
        expect(mail).toBeDefined();
    }).toPass({ timeout: 60_000, intervals: [1_000, 2_000, 3_000] });
    headline = mail!.Subject;
    expect(await mailsTo(request, OWN_MAILPIT, headline)).toHaveLength(0);

    await page.goto(`${NOTIFICA_MAILPIT}/view/${mail!.ID}`);
    await expect(page.getByText(headline).first()).toBeVisible();
    await shot(page, '20-eco-budget-alert-via-notifica', { audit: false });
});

test('a retried alert is the same message in notifica-api, sent once', video('aviso-reenviado-uma-vez-so'), async ({ request }) => {
    expect(headline).not.toBe('');

    // Rebuild the queued notification exactly as a job retry would (same id → same
    // Idempotency-Key) and push it through the real adapter again.
    const php = [
        "$u = App\\Models\\User::query()->where('username', 'Matheus')->firstOrFail();",
        "$r = $u->notifications()->where('type', App\\Notifications\\BudgetThresholdReached::class)->latest()->firstOrFail();",
        '$d = $r->data;',
        "$n = new App\\Notifications\\BudgetThresholdReached($d['category'], $d['month'], $d['threshold'], $d['spent'], $d['planned']);",
        '$n->id = $r->id;',
        'app(App\\Notifications\\Channels\\NotificaApiChannel::class)->send($u, $n);',
        "echo PHP_EOL.json_encode(['body' => $n->toNotifica($u)->toArray()]).PHP_EOL;",
    ].join(' ');
    const output = execFileSync('docker', [
        ...COMPOSE, 'exec', '-T', '--user', 'www-data', '-e', 'HOME=/tmp', 'app', 'php', 'artisan', 'tinker', '--execute', php,
    ], { encoding: 'utf8' });
    const line = output.split('\n').find((text) => text.startsWith('{"body"'));
    expect(line, output).toBeDefined();
    const { body } = JSON.parse(line!) as { body: { dedupe_key: string; data: { headline: string } } };
    expect(body.data.headline).toBe(headline);

    // The service answers the same request with the original message (200, not 202)…
    const again = await request.post(`${NOTIFICA}/v1/messages`, {
        headers: { Authorization: `Bearer ${NOTIFICA_KEY}`, 'Idempotency-Key': body.dedupe_key },
        data: body,
    });
    expect(again.status()).toBe(200);
    const { id } = (await again.json()) as { id: string };

    // …which was delivered…
    await expect(async () => {
        const message = await request.get(`${NOTIFICA}/v1/messages/${id}`, { headers: { Authorization: `Bearer ${NOTIFICA_KEY}` } });
        expect(message.status()).toBe(200);
        expect(((await message.json()) as { status: string }).status).toBe('sent');
    }).toPass({ timeout: 30_000, intervals: [1_000, 2_000] });

    // …exactly once.
    await new Promise((resolve) => setTimeout(resolve, 3_000));
    expect(await mailsTo(request, NOTIFICA_MAILPIT, headline)).toHaveLength(1);
});
