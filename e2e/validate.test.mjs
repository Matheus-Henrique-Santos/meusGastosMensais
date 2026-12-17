// Testes do e2e/validate.mjs (node --test e2e/validate.test.mjs; sem dependências).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseArgs, stamp, summarize, summaryLine } from './validate.mjs';

test('parseArgs: padrão, --base-url e --out', () => {
    assert.deepEqual(parseArgs([]), { baseUrl: 'http://localhost:8020', out: null });
    assert.deepEqual(parseArgs(['--base-url', 'http://localhost:9123', '--out', 'x']), {
        baseUrl: 'http://localhost:9123',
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
