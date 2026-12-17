import { defineConfig, devices } from '@playwright/test';
import { join } from 'node:path';

/**
 * Runs against a stack that is already up (docker compose up -d --wait, or ./dev.sh).
 * BASE_URL defaults to the compose port.
 *
 * VALIDATE_OUT (set by `dev.sh validate` / `dev.ps1 Validate`, see validate.mjs) sends the
 * HTML report, the JSON results and the failure traces to that folder instead.
 */
const out = process.env.VALIDATE_OUT;

export default defineConfig({
    testDir: './tests',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 60_000,
    expect: { timeout: 10_000 },
    outputDir: out ? join(out, 'falhas') : 'test-results',
    reporter: out
        ? [
              ['list'],
              ['html', { open: 'never', outputFolder: join(out, 'relatorio') }],
              ['json', { outputFile: join(out, 'resultado.json') }],
          ]
        : [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]],
    use: {
        baseURL: process.env.BASE_URL ?? 'http://localhost:8020',
        locale: 'pt-BR',
        timezoneId: 'America/Sao_Paulo',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 900 } } },
    ],
});
