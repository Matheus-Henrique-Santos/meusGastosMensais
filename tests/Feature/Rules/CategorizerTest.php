<?php

use App\Enums\CategoryKind;
use App\Enums\TransactionType;
use App\Finance\Categorizer;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Models\Account;
use App\Models\CategorizationRule;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->checking = Account::factory()->for($this->user)->create();
    $this->card = Account::factory()->for($this->user)->create();
    $this->transport = Category::factory()->for($this->user)->create(['name' => 'Transporte', 'kind' => CategoryKind::Expense]);
    $this->food = Category::factory()->for($this->user)->create(['name' => 'Alimentação', 'kind' => CategoryKind::Expense]);
    $this->refunds = Category::factory()->for($this->user)->income()->create(['name' => 'Reembolsos']);

    $this->rule = fn (Category $category, string $contains, array $extra = []) => CategorizationRule::factory()
        ->for($this->user)
        ->for($category)
        ->create(['contains' => $contains, ...$extra]);

    $this->categorize = fn (string $description, string $amount, ?Account $account = null) => Categorizer::for($this->user)
        ->categoryFor($description, Money::parse($amount), ($account ?? $this->checking)->id);
});

it('matches descriptions ignoring case, accents and repeated spaces', function () {
    ($this->rule)($this->transport, 'Uber  Trip');

    expect(($this->categorize)('PAG*UBER TRIP SAO PAULO', '-23,90'))->toBe($this->transport->id)
        ->and(($this->categorize)('Úber trip', '-10,00'))->toBe($this->transport->id)
        ->and(($this->categorize)('99 taxi', '-10,00'))->toBeNull();
});

it('only applies a rule to entries of its category kind', function () {
    ($this->rule)($this->transport, 'uber');
    ($this->rule)($this->refunds, 'estorno');

    expect(($this->categorize)('Uber', '15,00'))->toBeNull()
        ->and(($this->categorize)('Estorno compra', '-15,00'))->toBeNull()
        ->and(($this->categorize)('Estorno compra', '15,00'))->toBe($this->refunds->id);
});

it('respects the account and the amount range', function () {
    ($this->rule)($this->food, 'mercado', ['account_id' => $this->card->id, 'min_amount' => Money::parse('10,00'), 'max_amount' => Money::parse('100,00')]);

    expect(($this->categorize)('Mercado', '-50,00', $this->card))->toBe($this->food->id)
        ->and(($this->categorize)('Mercado', '-10,00', $this->card))->toBe($this->food->id)
        ->and(($this->categorize)('Mercado', '-100,01', $this->card))->toBeNull()
        ->and(($this->categorize)('Mercado', '-9,99', $this->card))->toBeNull()
        ->and(($this->categorize)('Mercado', '-50,00', $this->checking))->toBeNull();
});

it('tries higher priority first, then the more specific text, then the older rule', function () {
    $older = ($this->rule)($this->transport, 'posto');
    ($this->rule)($this->food, 'posto');
    ($this->rule)($this->food, 'posto shell conveniencia');

    expect(($this->categorize)('Posto Ipiranga', '-200,00'))->toBe($older->category_id)
        ->and(($this->categorize)('POSTO SHELL CONVENIENCIA', '-12,00'))->toBe($this->food->id);

    ($this->rule)($this->food, 'ipiranga', ['priority' => 10]);

    expect(($this->categorize)('Posto Ipiranga', '-200,00'))->toBe($this->food->id);
});

it('categorises only entries without a category and never transfers', function () {
    ($this->rule)($this->transport, 'uber');

    $loose = Transaction::factory()->for($this->checking)->create(['user_id' => $this->user->id, 'description' => 'Uber']);
    $manual = Transaction::factory()->for($this->checking)->create(['user_id' => $this->user->id, 'description' => 'Uber', 'category_id' => $this->food->id]);
    $transfer = Transaction::factory()->for($this->checking)->create(['user_id' => $this->user->id, 'description' => 'Uber', 'type' => TransactionType::Transfer, 'transfer_id' => (string) str()->uuid()]);
    $foreign = Transaction::factory()->create(['description' => 'Uber']);

    expect(Categorizer::for($this->user)->applyToUncategorized())->toBe(1)
        ->and($loose->fresh()->category_id)->toBe($this->transport->id)
        ->and($manual->fresh()->category_id)->toBe($this->food->id)
        ->and($transfer->fresh()->category_id)->toBeNull()
        ->and($foreign->fresh()->category_id)->toBeNull();
});

it('categorises imported lines and shows the category in the preview', function () {
    ($this->rule)($this->food, 'padaria');
    $line = fn (string $description, string $amount) => new StatementLine(CarbonImmutable::parse('2026-12-01'), Money::parse($amount), $description);
    $importer = app(StatementImporter::class);

    $preview = $importer->preview($this->checking, [$line('Padaria Pão Quente', '-8,00'), $line('Farmácia', '-30,00')]);
    expect(array_map(fn ($row) => $row->categoryId, $preview))->toBe([$this->food->id, null]);

    $importer->import($this->user, $this->checking, [$line('Padaria Pão Quente', '-8,00'), $line('Farmácia', '-30,00')], 'a.csv', 'csv');

    expect(Transaction::query()->orderBy('id')->pluck('category_id')->all())->toBe([$this->food->id, null]);
});
