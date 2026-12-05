<?php

namespace App\Banking\Drivers;

use App\Banking\BankAggregator;
use App\Banking\ExternalAccount;
use App\Banking\ProviderUnavailable;
use App\Import\StatementLine;
use App\Models\BankConnection;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * A demo bank with two accounts and a few months of plausible movements. Everything
 * is derived from the connection id and the date, so the same day always yields the
 * same lines with the same ids, like a real provider would. Lets the whole flow
 * (connect, link, sync, webhook) run locally and in tests without any network.
 */
class FakeAggregator implements BankAggregator
{
    public const HISTORY_DAYS = 90;

    /** Connection ids starting with this simulate a provider that is down. */
    public const BROKEN_PREFIX = 'broken-';

    private const MERCHANTS = [
        ['Supermercado Bom Preço', 4500, 32000],
        ['Padaria Pão Quente', 800, 4500],
        ['Posto Avenida', 9000, 25000],
        ['Farmácia Saúde', 1500, 12000],
        ['Uber *Trip', 1200, 5500],
        ['iFood *Pedido', 2800, 9800],
        ['Streaming Play', 3990, 3990],
        ['Livraria Página', 3500, 15000],
    ];

    public function connect(string $reference): string
    {
        return 'fake-'.Str::lower(Str::random(20));
    }

    public function accounts(BankConnection $connection): array
    {
        $this->ensureAvailable($connection);

        return [
            new ExternalAccount('checking', 'Banco Demonstração · Conta corrente', '•••• '.$this->digits($connection, 'checking')),
            new ExternalAccount('savings', 'Banco Demonstração · Poupança', '•••• '.$this->digits($connection, 'savings')),
        ];
    }

    public function transactions(BankConnection $connection, string $externalAccountId, CarbonImmutable $since): array
    {
        $this->ensureAvailable($connection);

        $today = CarbonImmutable::today();
        $from = $since->startOfDay()->max($today->subDays(self::HISTORY_DAYS));
        $lines = [];

        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            foreach ($this->linesOn($connection, $externalAccountId, $day) as $line) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * @return list<StatementLine>
     */
    private function linesOn(BankConnection $connection, string $account, CarbonImmutable $day): array
    {
        $id = fn (string $suffix): string => "fake:{$account}:{$day->format('Ymd')}:{$suffix}";

        if ($account === 'savings') {
            return $day->day === 1
                ? [new StatementLine($day, Money::fromCents(50000), 'Aplicação programada', $id('apl'))]
                : [];
        }

        $lines = [];

        if ($day->day === 5) {
            $lines[] = new StatementLine($day, Money::fromCents(650000), 'Salário Empresa Exemplo', $id('sal'));
        }

        if ($day->day === 10) {
            $lines[] = new StatementLine($day, Money::fromCents(-180000), 'Aluguel', $id('alu'));
        }

        $seed = $this->seed($connection, $account.$day->toDateString());

        // Roughly one purchase every other day, never on the same day as the rent.
        if ($seed % 2 === 0 && $day->day !== 10) {
            [$merchant, $min, $max] = self::MERCHANTS[$seed % count(self::MERCHANTS)];
            $cents = $min + intdiv($seed, 7) % ($max - $min + 1);
            $lines[] = new StatementLine($day, Money::fromCents(-$cents), $merchant, $id('cmp'));
        }

        return $lines;
    }

    private function ensureAvailable(BankConnection $connection): void
    {
        if (str_starts_with($connection->external_id, self::BROKEN_PREFIX)) {
            throw new ProviderUnavailable('O banco de demonstração está fora do ar.');
        }
    }

    private function digits(BankConnection $connection, string $account): string
    {
        return str_pad((string) ($this->seed($connection, $account) % 10000), 4, '0', STR_PAD_LEFT);
    }

    private function seed(BankConnection $connection, string $salt): int
    {
        return crc32($connection->external_id.'|'.$salt);
    }
}
