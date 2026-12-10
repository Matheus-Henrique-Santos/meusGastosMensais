<?php

use App\Enums\AlertChannel;
use App\Enums\HouseholdRole;
use App\Enums\TransactionType;
use App\Finance\Entry;
use App\Finance\Ledger;
use App\Households\Households;
use App\Livewire\Profile\AlertPreferences;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use App\Notifications\Channels\NotificaApiChannel;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create(['email' => 'ana@example.com']);
    $this->checking = Account::factory()->for($this->user)->create();
    $this->food = Category::factory()->for($this->user)->create(['name' => 'Alimentação']);
    Budget::factory()->for($this->food)->create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => Money::parse('100,00')]);
});

function notificaOn(): void
{
    config([
        'alerts.driver' => 'notifica-api',
        'alerts.notifica_api.url' => 'https://notifica.test',
        'alerts.notifica_api.key' => 'nt_test_key',
        'alerts.notifica_api.retry_sleep_ms' => 0,
    ]);
}

function spendOnFood(object $test, string $amount): void
{
    app(Ledger::class)->save($test->user, new Entry(
        type: TransactionType::Expense,
        amount: Money::parse($amount),
        occurredOn: CarbonImmutable::parse('2026-12-10'),
        description: 'Mercado',
        accountId: $test->checking->id,
        categoryId: $test->food->id,
    ));
}

it('keeps sending by e-mail with the default driver, whatever the preference', function () {
    Notification::fake();
    $this->user->forceFill(['alert_channel' => AlertChannel::WhatsApp, 'phone' => '11987654321'])->save();

    spendOnFood($this, '85,00');

    Notification::assertSentTo($this->user, BudgetThresholdReached::class, fn ($n, array $channels): bool => $channels === ['database', 'mail']);
});

it('sends by WhatsApp through notifica-api once per threshold', function () {
    notificaOn();
    Mail::fake();
    Http::fake(['notifica.test/v1/messages' => Http::response(['id' => 'msg_1'], 202)]);
    $this->user->forceFill(['alert_channel' => AlertChannel::WhatsApp, 'phone' => '11987654321'])->save();

    spendOnFood($this, '85,00');
    spendOnFood($this, '1,00');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer nt_test_key')
        && $request['channel'] === 'whatsapp'
        && $request['to'] === '+5511987654321'
        && $request['template'] === 'budget_alert'
        && $request['data']['threshold'] === 80
        && $request['data']['spent'] === 'R$ 85,00'
        && str_starts_with($request['dedupe_key'], 'budget-alert:')
        && $request->header('Idempotency-Key') === [$request['dedupe_key']]);
    Mail::assertNothingOutgoing();
    expect($this->user->notifications()->count())->toBe(1);
});

it('falls back to e-mail through notifica-api when WhatsApp has no mobile number', function () {
    notificaOn();
    Http::fake(['notifica.test/v1/messages' => Http::response(['id' => 'msg_1'], 202)]);
    $this->user->forceFill(['alert_channel' => AlertChannel::WhatsApp, 'phone' => '1133334444'])->save();

    spendOnFood($this, '100,00');

    Http::assertSent(fn (Request $request): bool => $request['channel'] === 'email' && $request['to'] === 'ana@example.com' && $request['data']['threshold'] === 100);
});

it('retries 5xx under the same key and fails loudly on a refused message', function () {
    notificaOn();
    Http::fake(['notifica.test/v1/messages' => Http::sequence()->push('busy', 503)->push(['id' => 'msg_1'], 202)->push(['type' => 'about:blank', 'title' => 'Unprocessable Entity', 'status' => 422, 'code' => 'unknown_template'], 422, ['Content-Type' => 'application/problem+json'])]);
    $notification = new BudgetThresholdReached('Alimentação', '2026-12', 80, 8000, 10000);
    $notification->id = 'fixed-id';

    (new NotificaApiChannel)->send($this->user, $notification);

    $keys = Http::recorded()->map(fn (array $pair): string => $pair[0]->header('Idempotency-Key')[0])->unique();
    expect($keys->all())->toBe(['budget-alert:fixed-id']);

    expect(fn () => (new NotificaApiChannel)->send($this->user, $notification))->toThrow(RuntimeException::class, '422 unknown_template');
});

it('sends household invitations by e-mail through notifica-api', function () {
    notificaOn();
    Http::fake(['notifica.test/v1/messages' => Http::response(['id' => 'msg_1'], 202)]);
    $households = app(Households::class);
    $households->create($this->user, 'Casa');

    $token = $households->invite($this->user, 'bruno@example.com', HouseholdRole::Member);

    Http::assertSent(fn (Request $request): bool => $request['channel'] === 'email'
        && $request['to'] === 'bruno@example.com'
        && $request['template'] === 'household_invitation'
        && str_contains($request['data']['url'], $token));
});

it('saves the alert preference with a mobile number', function () {
    $this->actingAs($this->user)->get(route('profile.alerts'))->assertOk()->assertSee('Receber avisos por');

    Livewire::actingAs($this->user)->test(AlertPreferences::class)
        ->set('channel', 'whatsapp')
        ->set('phone', '')
        ->call('save')
        ->assertHasErrors('phone')
        ->set('phone', '(11) 3333-4444')
        ->call('save')
        ->assertHasErrors('phone')
        ->set('phone', '(11) 98765-4321')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('phone', '(11) 98765-4321')
        ->assertSee('os avisos seguem por e-mail');

    expect($this->user->fresh())
        ->alert_channel->toBe(AlertChannel::WhatsApp)
        ->phone->toBe('11987654321');

    Livewire::actingAs($this->user)->test(AlertPreferences::class)
        ->set('channel', 'sms')
        ->call('save')
        ->assertHasErrors('channel');
});
