<?php

namespace Database\Seeders;

use App\Actions\CreateDefaultCategories;
use App\Enums\AccountType;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Gives a user the demo books: default categories, four accounts (one of them a
 * credit card) and a month of history written through the Ledger. Idempotent: the
 * history is only written while the user has no transactions.
 */
class DemoFinances
{
    public function __construct(
        private readonly CreateDefaultCategories $createDefaultCategories,
        private readonly Ledger $ledger,
    ) {}

    public function seed(User $user): void
    {
        $this->createDefaultCategories->handle($user);

        foreach ([
            ['Banco Digital', AccountType::Checking, '2.350,00', []],
            ['Poupança', AccountType::Savings, '8.000,00', []],
            ['Carteira', AccountType::Wallet, '120,00', []],
            ['Cartão Roxo', AccountType::CreditCard, '0,00', ['closing_day' => 3, 'due_day' => 10, 'credit_limit' => Money::parse('4.000,00')]],
        ] as [$name, $type, $openingBalance, $billing]) {
            $user->accounts()->firstOrCreate(['name' => $name], ['type' => $type, 'opening_balance' => Money::parse($openingBalance), ...$billing]);
        }

        if ($user->accounts()->whereHas('transactions')->exists()) {
            return;
        }

        $account = fn (string $name): int => $user->accounts()->where('name', $name)->valueOrFail('id');
        $category = fn (string $name): int => $user->categories()->where('name', $name)->valueOrFail('id');
        $month = CarbonImmutable::today()->startOfMonth();

        foreach ([
            [TransactionType::Income, '6.200,00', 4, 'Salário', 'Banco Digital', 'Salário'],
            [TransactionType::Expense, '1.850,00', 5, 'Aluguel', 'Banco Digital', 'Aluguel'],
            [TransactionType::Expense, '612,37', 7, 'Mercado do mês', 'Banco Digital', 'Mercado'],
            [TransactionType::Expense, '89,90', 9, 'Internet fibra', 'Banco Digital', 'Internet'],
            [TransactionType::Expense, '54,00', 10, 'Farmácia', 'Carteira', 'Farmácia'],
            [TransactionType::Expense, '39,90', 12, 'Streaming', 'Cartão Roxo', 'Assinaturas'],
        ] as [$type, $amount, $day, $description, $accountName, $categoryName]) {
            $this->ledger->save($user, new Entry(
                type: $type,
                amount: Money::parse($amount),
                occurredOn: $month->addDays($day - 1),
                description: $description,
                accountId: $account($accountName),
                categoryId: $category($categoryName),
            ));
        }

        $this->ledger->purchase($user, new Entry(
            type: TransactionType::Expense,
            amount: Money::parse('2.399,00'),
            occurredOn: $month->addDays(14),
            description: 'Notebook',
            accountId: $account('Cartão Roxo'),
        ), installments: 10);

        $this->ledger->save($user, new Entry(
            type: TransactionType::Transfer,
            amount: Money::parse('1.000,00'),
            occurredOn: $month->addDays(4),
            description: 'Reserva de emergência',
            accountId: $account('Banco Digital'),
            toAccountId: $account('Poupança'),
        ));

        $this->ledger->save($user, new Entry(
            type: TransactionType::Expense,
            amount: Money::parse('148,20'),
            occurredOn: $month->addDays(19),
            description: 'Conta de energia',
            accountId: $account('Banco Digital'),
            categoryId: $category('Energia'),
            paid: false,
        ));
    }
}
