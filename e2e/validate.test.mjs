// Testes do e2e/validate.mjs (node --test e2e/validate.test.mjs; sem dependências).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { listVideos, parseArgs, slug, stamp, summarize, summaryLine, videoPage } from './validate.mjs';

test('parseArgs: padrão, --video, --only, --base-url e --out', () => {
    assert.deepEqual(parseArgs([]), { baseUrl: 'http://localhost:8020', video: false, only: null, out: null });
    assert.deepEqual(parseArgs(['--base-url', 'http://localhost:9123', '--video', '--only', 'login', '--out', 'x']), {
        baseUrl: 'http://localhost:9123',
        video: true,
        only: 'login',
        out: 'x',
    });
    assert.throws(() => parseArgs(['--bogus']), /desconhecido/);
    assert.throws(() => parseArgs(['--base-url']), /desconhecido/);
});

test('stamp: pasta ordenável no horário local, com zeros à esquerda', () => {
    assert.equal(stamp(new Date(2026, 0, 5, 7, 3)), '2026-01-05_0703');
    assert.equal(stamp(new Date(2026, 11, 17, 16, 45)), '2026-12-17_1645');
});

test('summarize: conta ok, falhas, não rodados e pulados em suítes aninhadas', () => {
    const report = {
        suites: [
            {
                title: 'main-flows.spec.ts',
                specs: [
                    { title: 'login', file: 'main-flows.spec.ts', tests: [{ status: 'expected' }] },
                    { title: 'estoque', file: 'main-flows.spec.ts', tests: [{ status: 'unexpected' }] },
                    { title: 'token', file: 'main-flows.spec.ts', tests: [{ status: 'skipped', annotations: [{ type: 'serial' }] }] },
                ],
                suites: [
                    {
                        title: 'telas',
                        specs: [{ title: 'celular', file: 'main-flows.spec.ts', tests: [{ status: 'flaky' }] }],
                    },
                ],
            },
            {
                title: 'services.spec.ts',
                specs: [
                    {
                        title: 'agenda',
                        file: 'services.spec.ts',
                        tests: [
                            { status: 'skipped', annotations: [{ type: 'serial' }, { type: 'skip', description: 'needs ECO=1' }] },
                            { status: 'skipped', annotations: [{ type: 'skip' }] },
                        ],
                    },
                ],
            },
        ],
    };
    const summary = summarize(report);
    assert.deepEqual(summary, {
        total: 4,
        passed: 2,
        failed: 1,
        notRun: 1,
        skipped: 2,
        failures: ['main-flows.spec.ts: estoque'],
    });
    assert.equal(
        summaryLine(summary),
        'Validação: 2/4 fluxos ok · 1 falhou · 1 não rodou (vêm depois de uma falha) · 2 pulados (pedem o notifica-api)',
    );
});

test('summaryLine: tudo ok mostra só a contagem', () => {
    assert.equal(summaryLine({ total: 10, passed: 10, failed: 0, notRun: 0, skipped: 0 }), 'Validação: 10/10 fluxos ok');
});

test('summarize: teste interrompido por timeout conta como falha com o caminho da suíte', () => {
    const report = {
        suites: [
            {
                title: 'a.spec.ts',
                suites: [{ title: 'grupo', specs: [{ title: 'lento', file: 'a.spec.ts', tests: [{ status: 'timedOut' }] }] }],
            },
        ],
    };
    const summary = summarize(report);
    assert.equal(summary.failed, 1);
    assert.deepEqual(summary.failures, ['a.spec.ts: grupo › lento']);
});

test('summarize: relatório vazio não quebra', () => {
    assert.deepEqual(summarize({}), { total: 0, passed: 0, failed: 0, notRun: 0, skipped: 0, failures: [] });
});

test('listVideos: nomes em ordem, com o celular do mesmo fluxo ao lado', () => {
    const video = (name, path) => ({ name, path, contentType: 'video/webm' });
    const report = {
        suites: [
            {
                title: 'main-flows.spec.ts',
                specs: [
                    {
                        title: 'the login page refuses a wrong password',
                        tests: [{ status: 'expected', annotations: [{ type: 'video', description: 'login-recusado' }], results: [{ attachments: [video('video', '/f/1.webm')] }] }],
                    },
                    // Pulado: sem vídeo e sem número.
                    { title: 'pulado', tests: [{ status: 'skipped', annotations: [{ type: 'skip' }], results: [] }] },
                    {
                        title: 'orçamento',
                        tests: [
                            {
                                status: 'unexpected',
                                annotations: [{ type: 'video', description: 'do-orcamento-a-entrega' }],
                                results: [{ attachments: [video('video-celular', '/f/2c.webm'), { name: 'screenshot', path: '/f/2.png', contentType: 'image/png' }, video('video', '/f/2.webm')] }],
                            },
                        ],
                    },
                ],
                suites: [{ title: 'telas', specs: [{ title: 'Telas no celular: visão geral', tests: [{ status: 'expected', results: [{ attachments: [video('video-celular', '/f/3.webm')] }] }] }] }],
            },
        ],
    };
    const videos = listVideos(report);
    assert.deepEqual(videos, [
        { from: '/f/1.webm', file: '01-login-recusado.webm', ok: true },
        { from: '/f/2.webm', file: '02-do-orcamento-a-entrega.webm', ok: false },
        { from: '/f/2c.webm', file: '02-do-orcamento-a-entrega-celular.webm', ok: false },
        { from: '/f/3.webm', file: '03-telas-no-celular-visao-geral.webm', ok: true },
    ]);
    const page = videoPage(videos);
    for (const { file } of videos) assert.ok(page.includes(`src="${file}"`) && page.includes(`href="${file}"`));
    assert.match(page, /<h2>01\. login recusado<\/h2>/);
    assert.match(page, /02\. do orcamento a entrega \(falhou\)/);
    assert.deepEqual(listVideos({}), []);
});

test('slug: sem acento, símbolo ou hífen nas pontas', () => {
    assert.equal(slug('Orçamento → aprovação!'), 'orcamento-aprovacao');
});
