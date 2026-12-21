#!/usr/bin/env node
// Validação local de 1 comando: chamado por `./dev.sh validate` e `.\dev.ps1 Validate`
// depois que a stack está de pé. Roda a mesma suíte e2e do CI contra a URL local e grava
// prints, relatório HTML e resultado JSON em validacao/<AAAA-MM-DD_HHmm>/ (fora do Git).
//
//   node e2e/validate.mjs [--base-url http://localhost:8020] [--out <pasta>]
//
// Código de saída: 0 tudo ok · 1 algum fluxo falhou · 2 erro de preparo/uso.
// Só usa a biblioteca padrão do Node (roda antes do npm ci).
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const E2E = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(E2E, '..');
const WINDOWS = process.platform === 'win32';

export function parseArgs(argv) {
    const options = { baseUrl: 'http://localhost:8020', out: null };
    for (let i = 0; i < argv.length; i++) {
        const arg = argv[i];
        if (arg === '--base-url' && argv[i + 1]) options.baseUrl = argv[++i];
        else if (arg === '--out' && argv[i + 1]) options.out = argv[++i];
        else throw new Error(`Argumento desconhecido: ${arg}`);
    }
    return options;
}

/** Pasta da execução, no horário local do PC: validacao/2026-12-17_1645. */
export function stamp(date = new Date()) {
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}_${pad(date.getHours())}${pad(date.getMinutes())}`;
}

/**
 * Conta os testes do relatório JSON do Playwright. "skipped" tem dois sentidos: pulado de
 * propósito (test.skip, anotação "skip": os fluxos que pedem o notifica-api) ou não rodou
 * porque um passo anterior da suíte serial falhou: esse conta contra a validação.
 */
export function summarize(report) {
    const result = { total: 0, passed: 0, failed: 0, notRun: 0, skipped: 0, failures: [] };
    const walk = (suite, path) => {
        const here = suite.title && !suite.title.endsWith('.ts') ? [...path, suite.title] : path;
        for (const spec of suite.specs ?? []) {
            for (const test of spec.tests ?? []) {
                if (test.status === 'skipped' && (test.annotations ?? []).some((a) => a.type === 'skip')) {
                    result.skipped++;
                    continue;
                }
                result.total++;
                if (test.status === 'skipped') result.notRun++;
                else if (test.status === 'expected' || test.status === 'flaky') result.passed++;
                else {
                    result.failed++;
                    result.failures.push(`${spec.file}: ${[...here, spec.title].join(' › ')}`);
                }
            }
        }
        for (const child of suite.suites ?? []) walk(child, here);
    };
    for (const suite of report.suites ?? []) walk(suite, []);
    return result;
}

/** Linha de resumo: "Validação: 6/7 fluxos ok · 1 falhou · 2 pulados (pedem o notifica-api)". */
export function summaryLine(summary) {
    const parts = [`Validação: ${summary.passed}/${summary.total} fluxos ok`];
    if (summary.failed) parts.push(`${summary.failed} ${summary.failed === 1 ? 'falhou' : 'falharam'}`);
    if (summary.notRun) parts.push(`${summary.notRun} não ${summary.notRun === 1 ? 'rodou' : 'rodaram'} (vêm depois de uma falha)`);
    if (summary.skipped) parts.push(`${summary.skipped} ${summary.skipped === 1 ? 'pulado' : 'pulados'} (pedem o notifica-api)`);
    return parts.join(' · ');
}

function run(command, args, options = {}) {
    // npm é npm.cmd no Windows: o Node só o executa via shell.
    const result = spawnSync(command, args, { stdio: 'inherit', shell: WINDOWS && command === 'npm', ...options });
    if (result.error) throw result.error;
    return result.status ?? 1;
}

function fail(message) {
    console.error(`ERRO: ${message}`);
    process.exit(2);
}

function ensureDependencies() {
    const installed = join(E2E, 'node_modules', '.package-lock.json');
    const lock = join(E2E, 'package-lock.json');
    if (existsSync(installed) && statSync(installed).mtimeMs >= statSync(lock).mtimeMs) return;
    console.log('Instalando as dependências do e2e (npm ci, só na primeira vez ou quando mudarem)...');
    if (run('npm', ['ci', '--no-audit', '--no-fund'], { cwd: E2E }) !== 0) fail('npm ci falhou em e2e/.');
}

function playwrightCli() {
    return join(E2E, 'node_modules', '@playwright', 'test', 'cli.js');
}

/** O Chromium do Playwright é baixado uma vez por versão (marcador em node_modules). */
function ensureBrowser() {
    const version = JSON.parse(readFileSync(join(E2E, 'node_modules', '@playwright', 'test', 'package.json'), 'utf8')).version;
    const marker = join(E2E, 'node_modules', `.validate-chromium-${version}`);
    if (existsSync(marker)) return;
    console.log(`Baixando o Chromium do Playwright ${version} (só na primeira vez)...`);
    if (run(process.execPath, [playwrightCli(), 'install', 'chromium'], { cwd: E2E }) !== 0) {
        fail('Não consegui baixar o Chromium. No WSL/Linux, se faltar biblioteca do sistema: sudo npx playwright install-deps chromium (dentro de e2e/).');
    }
    writeFileSync(marker, new Date().toISOString());
}

function main() {
    let options;
    try {
        options = parseArgs(process.argv.slice(2));
    } catch (error) {
        fail(error.message);
    }
    const [major] = process.versions.node.split('.').map(Number);
    if (major < 20) fail(`Node.js 20 ou mais novo é necessário (encontrado ${process.versions.node}).`);

    const out = resolve(ROOT, options.out ?? join('validacao', stamp()));
    const shots = join(out, 'screenshots');
    mkdirSync(shots, { recursive: true });

    ensureDependencies();
    ensureBrowser();

    console.log(`\nValidando ${options.baseUrl} (login Matheus / 123)...\n`);
    const env = { ...process.env, BASE_URL: options.baseUrl, VALIDATE_OUT: out, SHOTS_DIR: shots };
    delete env.ECO;
    const resultFile = join(out, 'resultado.json');
    rmSync(resultFile, { force: true }); // segunda execução no mesmo minuto: nunca ler o resultado antigo
    const status = run(process.execPath, [playwrightCli(), 'test'], { cwd: E2E, env });

    if (!existsSync(resultFile)) fail(`O Playwright não gerou ${resultFile} (código ${status}).`);
    const summary = summarize(JSON.parse(readFileSync(resultFile, 'utf8')));
    const where = (path) => relative(process.cwd(), path) || '.';

    console.log('');
    console.log(summaryLine(summary));
    for (const failure of summary.failures) console.log(`  FALHOU  ${failure}`);
    console.log(`Relatório: ${where(join(out, 'relatorio', 'index.html'))}`);
    console.log(`Prints:    ${where(shots)}`);
    if (summary.failed > 0) console.log(`Falhas (print e trace de cada uma): ${where(join(out, 'falhas'))}`);

    const ok = status === 0 && summary.failed === 0 && summary.notRun === 0 && summary.passed > 0;
    process.exit(ok ? 0 : 1);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) main();
