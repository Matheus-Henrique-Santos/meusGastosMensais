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
 * - GET /v1/transactions?account_ref&limit&cursor → {data[{posted_on, amount_cents, description, fitid, file_index}], next_cursor}
 *   (listed by date; file_index, since 0.7.0, is the position in the file, null before)
 * - errors are application/problem+json.
 *
 * Every file goes to its own account_ref ("mg-<account>-<sha256 prefix>"): duplicates
 * across files are this app's call (StatementImporter), and a preview that is never
 * confirmed must not make the service treat those lines as already seen next time.
 * The Idempotency-Key ties preview and confirmation to one import in the service.
 *
 * Lines are listed by account_ref, not by import_id: an import only owns the lines it
 * stored first, so the hourly re-send after an internal failure (see read()) can come
 * back with every line counted as a duplicate of an earlier attempt and none of its own.
 * Since the account_ref is unique to the file, it holds exactly this file's lines.
 * They come back by date and are put back in the order of the file (file_index), the
 * same order the local parser gives, so the preview reads like the statement.
 */
final class ExtratoApiStatementReader implements StatementReader
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const PAGE_SIZE = 200;

    /** hrtime (ns) after which no new request starts: one budget for the whole read. */
    private int $deadline = 0;

    public function __construct(private readonly LocalStatementReader $local) {}

    public function ofx(Account $account, string $content): array
    {
        try {
            return $this->read($account, $content);
        } catch (ExtratoUnavailable $exception) {
            if (! (bool) config('imports.extrato_api.fallback', true)) {
                throw StatementParseError::serviceUnavailable();
            }

            // A refused key or a request the service no longer accepts will not fix itself.
            $misconfigured = preg_match('/^HTTP (401|403|422)\b/', $exception->getMessage()) === 1;
            Log::log($misconfigured ? 'error' : 'warning', 'extrato-api indisponível; extrato lido localmente.', ['reason' => $exception->getMessage()]);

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
        $this->deadline = hrtime(true) + max(1, (int) config('imports.extrato_api.wait_seconds', 15)) * 1_000_000_000;
        $sha256 = hash('sha256', $content);
        $accountRef = self::accountRef($account, $sha256);
        $key = 'mg:'.$account->getKey().':'.$sha256;

        $import = $this->send($content, $accountRef, $key);

        // Idempotency keys never expire in the service, so an import that failed for an
        // internal reason (worker out of retries) would answer every resend of this file.
        // Such a failure gets one fresh import per hour; the lines are listed by
        // account_ref, so the result does not depend on which import stored them.
        if ($import['status'] === 'failed' && ! self::isFileProblem($import)) {
            $import = $this->send($content, $accountRef, $key.':r'.now()->format('YmdH'));
        }

        if ($import['status'] === 'failed') {
            if (! self::isFileProblem($import)) {
                throw new ExtratoUnavailable('importação falhou no serviço');
            }

            $reason = (string) preg_replace('/^ofx:\s*(arquivo inválido:\s*)?/u', '', (string) $import['failure_reason']);

            throw StatementParseError::unreadable($reason !== '' ? $reason : 'arquivo ilegível');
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

        return $this->withLocalDescriptions($lines, $account, $content);
    }

    /**
     * @return array<mixed>
     */
    private function send(string $content, string $accountRef, string $idempotencyKey): array
    {
        return $this->waitFor($this->json(fn () => $this->client()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->attach('file', $content, 'extrato.ofx')
            ->post('/v1/imports', ['account_ref' => $accountRef, 'format' => 'ofx'])));
    }

    /**
     * The service's OFX reader reports unreadable files as "ofx: …"; anything else
     * (internal error after its retries) says nothing about the file.
     *
     * @param  array<mixed>  $import
     */
    private static function isFileProblem(array $import): bool
    {
        return is_string($import['failure_reason'] ?? null) && str_starts_with($import['failure_reason'], 'ofx:');
    }

    /**
     * Lines without a FITID are keyed by date, amount and description (StatementImporter).
     * The service joins NAME and MEMO ("NAME - MEMO") where the local parser keeps the
     * MEMO, so those lines take the local description back: the same file then gets the
     * same import keys with either reader, and switching drivers (or the fallback)
     * never duplicates them. A line is matched by date, cents and the service text
     * ending with the local one; when the local parser cannot read the file, the
     * service's descriptions stay.
     *
     * @param  list<StatementLine>  $lines
     * @return list<StatementLine>
     */
    private function withLocalDescriptions(array $lines, Account $account, string $content): array
    {
        if (array_filter($lines, fn (StatementLine $line) => $line->externalId === null) === []) {
            return $lines;
        }

        try {
            $local = array_values(array_filter($this->local->ofx($account, $content), fn (StatementLine $line) => $line->externalId === null || $line->externalId === ''));
        } catch (StatementParseError) {
            return $lines;
        }

        return array_map(function (StatementLine $line) use (&$local): StatementLine {
            if ($line->externalId !== null) {
                return $line;
            }

            $remote = Text::normalize($line->description);

            foreach ($local as $index => $candidate) {
                $mine = Text::normalize($candidate->description);

                if ($candidate->date->isSameDay($line->date) && $candidate->amount->cents === $line->amount->cents
                    && $mine !== '' && str_ends_with($remote, $mine)) {
                    unset($local[$index]);

                    return new StatementLine($line->date, $line->amount, $candidate->description, null);
                }
            }

            return $line;
        }, $lines);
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
            if ($attempts-- <= 0 || hrtime(true) >= $this->deadline) {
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
        [$rows, $cursor, $pages] = [[], null, 0];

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
                $rows[] = [self::fileIndex($transaction), count($rows), $this->line($transaction)];
            }

            $cursor = $page['next_cursor'] ?? null;
        } while (is_string($cursor) && $cursor !== '');

        // File order; lines without a position (stored before the service had it) keep
        // their date order after the others.
        usort($rows, fn (array $a, array $b) => [$a[0] ?? PHP_INT_MAX, $a[1]] <=> [$b[0] ?? PHP_INT_MAX, $b[1]]);

        return array_map(fn (array $row) => $row[2], $rows);
    }

    private static function fileIndex(mixed $transaction): ?int
    {
        $index = is_array($transaction) ? $transaction['file_index'] ?? null : null;

        if ($index !== null && (! is_int($index) || $index < 1)) {
            throw new ExtratoUnavailable('posição no arquivo inválida');
        }

        return $index;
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

        // Every request fits in what is left of the budget, so the whole read (both on
        // preview and on confirmation) stays well under PHP's max_execution_time.
        $left = (int) ceil(($this->deadline - hrtime(true)) / 1_000_000_000);

        if ($this->deadline > 0 && $left <= 0) {
            throw new ExtratoUnavailable('prazo esgotado');
        }

        $timeout = max(1, (int) config('imports.extrato_api.timeout', 10));

        return Http::baseUrl((string) config('imports.extrato_api.url'))
            ->withToken($key)
            ->acceptJson()
            ->connectTimeout(min(3, $timeout))
            ->timeout($this->deadline > 0 ? min($timeout, $left) : $timeout);
    }
}
