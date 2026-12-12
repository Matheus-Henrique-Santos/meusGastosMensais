<?php

namespace App\Import;

use App\Models\Account;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Reads OFX statements through the extrato-api service (OFX 1.x/2.x, latin-1 or UTF-8,
 * exact cents, statements with more than one account refused).
 *
 * Contract used (extrato-api v1, bearer API key "ex_…"):
 * - POST /v1/imports multipart {file, account_ref, format=ofx} with Idempotency-Key
 *   → 202 Import (200 with the same import on a replay)
 * - GET /v1/imports/{id} → Import {status queued|processing|done|failed, counts, errors[{index, message}], failure_reason}
 * - GET /v1/transactions?account_ref&limit&cursor → {data[{posted_on, amount_cents, description, fitid}], next_cursor}
 * - errors are application/problem+json.
 *
 * Every file goes to its own account_ref ("mg-<account>-<sha256 prefix>"): duplicates
 * across files are this app's call (StatementImporter), and a preview that is never
 * confirmed must not make the service treat those lines as already seen next time.
 * The Idempotency-Key ties preview and confirmation to one import in the service.
 */
final class ExtratoApiStatementReader implements StatementReader
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const PAGE_SIZE = 200;

    public function __construct(private readonly LocalStatementReader $local) {}

    public function ofx(Account $account, string $content): array
    {
        try {
            return $this->read($account, $content);
        } catch (ExtratoUnavailable $exception) {
            if (! (bool) config('imports.extrato_api.fallback', true)) {
                throw StatementParseError::serviceUnavailable();
            }

            Log::warning('extrato-api indisponível; extrato lido localmente.', ['reason' => $exception->getMessage()]);

            return $this->local->ofx($account, $content);
        }
    }

    public static function accountRef(Account $account, string $sha256): string
    {
        return 'mg-'.$account->getKey().'-'.substr($sha256, 0, 16);
    }

    /**
     * @return list<StatementLine>
     */
    private function read(Account $account, string $content): array
    {
        $sha256 = hash('sha256', $content);
        $accountRef = self::accountRef($account, $sha256);

        $import = $this->json(fn () => $this->client()
            ->withHeaders(['Idempotency-Key' => 'mg:'.$account->getKey().':'.$sha256])
            ->attach('file', $content, 'extrato.ofx')
            ->post('/v1/imports', ['account_ref' => $accountRef, 'format' => 'ofx']));

        $import = $this->waitFor($import);

        if ($import['status'] === 'failed') {
            $reason = $import['failure_reason'] ?? null;

            throw StatementParseError::unreadable(is_string($reason) && $reason !== '' ? $reason : 'arquivo ilegível');
        }

        $total = (int) ($import['counts']['total'] ?? 0);

        if ($total > StatementImporter::MAX_LINES) {
            throw StatementParseError::tooManyLines(StatementImporter::MAX_LINES);
        }

        $error = $import['errors'][0] ?? null;

        if (is_array($error)) {
            throw StatementParseError::invalidLine((int) ($error['index'] ?? 0), rtrim((string) ($error['message'] ?? 'lançamento inválido'), '.'));
        }

        $lines = $this->transactions($accountRef);

        if ($lines === []) {
            throw StatementParseError::empty();
        }

        return $lines;
    }

    /**
     * @param  array<mixed>  $import
     * @return array<mixed>
     */
    private function waitFor(array $import): array
    {
        $id = $import['id'] ?? null;

        if (! is_string($id) || preg_match(self::UUID, $id) !== 1) {
            throw new ExtratoUnavailable('resposta sem id de importação');
        }

        $pollMs = max(1, (int) config('imports.extrato_api.poll_ms', 250));
        $attempts = (int) ceil(max(1, (int) config('imports.extrato_api.wait_seconds', 15)) * 1000 / $pollMs);

        while (in_array($import['status'] ?? null, ['queued', 'processing'], true)) {
            if ($attempts-- <= 0) {
                throw new ExtratoUnavailable('importação não terminou no prazo');
            }

            Sleep::for($pollMs)->milliseconds();
            $import = $this->json(fn () => $this->client()->get('/v1/imports/'.$id));
        }

        if (! in_array($import['status'] ?? null, ['done', 'failed'], true)) {
            throw new ExtratoUnavailable('situação de importação desconhecida');
        }

        return $import;
    }

    /**
     * @return list<StatementLine>
     */
    private function transactions(string $accountRef): array
    {
        [$lines, $cursor, $pages] = [[], null, 0];

        do {
            if (++$pages > intdiv(StatementImporter::MAX_LINES, self::PAGE_SIZE) + 1) {
                throw StatementParseError::tooManyLines(StatementImporter::MAX_LINES);
            }

            $page = $this->json(fn () => $this->client()->get('/v1/transactions', array_filter([
                'account_ref' => $accountRef,
                'limit' => self::PAGE_SIZE,
                'cursor' => $cursor,
            ], fn ($value) => $value !== null)));

            if (! is_array($page['data'] ?? null)) {
                throw new ExtratoUnavailable('lista de transações inesperada');
            }

            foreach ($page['data'] as $transaction) {
                $lines[] = $this->line($transaction);
            }

            $cursor = $page['next_cursor'] ?? null;
        } while (is_string($cursor) && $cursor !== '');

        return $lines;
    }

    private function line(mixed $transaction): StatementLine
    {
        $date = is_array($transaction) && is_string($transaction['posted_on'] ?? null) ? Text::date($transaction['posted_on']) : null;
        $cents = is_array($transaction) ? $transaction['amount_cents'] ?? null : null;
        $description = is_array($transaction) ? $transaction['description'] ?? null : null;
        $fitid = is_array($transaction) ? $transaction['fitid'] ?? null : null;

        if ($date === null || ! is_int($cents) || ! is_string($description) || ($fitid !== null && ! is_string($fitid))) {
            throw new ExtratoUnavailable('transação em formato inesperado');
        }

        return new StatementLine($date, Money::fromCents($cents), Text::description($description), $fitid !== '' ? $fitid : null);
    }

    /**
     * @param  callable(): mixed  $send
     * @return array<mixed>
     */
    private function json(callable $send): array
    {
        try {
            $response = $send();
        } catch (ConnectionException $exception) {
            throw new ExtratoUnavailable('fora do ar', previous: $exception);
        }

        if (! $response instanceof Response) {
            throw new ExtratoUnavailable('resposta HTTP inesperada');
        }

        if (! $response->successful()) {
            $code = $response->json('code');

            throw new ExtratoUnavailable('HTTP '.$response->status().(is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/', $code) === 1 ? ' '.$code : ''));
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new ExtratoUnavailable('resposta sem JSON');
        }

        return $body;
    }

    private function client(): PendingRequest
    {
        $key = config('imports.extrato_api.key');

        if (! is_string($key) || $key === '') {
            throw new ExtratoUnavailable('sem EXTRATO_API_KEY');
        }

        return Http::baseUrl((string) config('imports.extrato_api.url'))
            ->withToken($key)
            ->acceptJson()
            ->timeout((int) config('imports.extrato_api.timeout', 10));
    }
}
