<?php

use App\Banking\WebhookSignature;
use App\Enums\ConnectionStatus;
use App\Jobs\SyncBankConnection;
use App\Models\BankConnection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['banking.providers.demo.webhook_secret' => 'segredo-de-teste']);
    Queue::fake();

    $this->connection = BankConnection::factory()->create(['external_id' => 'fake-abc']);
});

/**
 * @param  array<string, mixed>  $payload
 */
function webhook(array $payload, ?string $secret = 'segredo-de-teste', ?int $timestamp = null, string $provider = 'demo'): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp ??= now()->getTimestamp();

    return test()->call('POST', "/webhooks/bancos/{$provider}", server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SIGNATURE' => $secret === null ? '' : WebhookSignature::sign($secret, $timestamp, $body),
    ], content: $body);
}

it('queues a sync for a correctly signed notification', function () {
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'])
        ->assertStatus(202)
        ->assertJson(['status' => 'accepted']);

    Queue::assertPushed(SyncBankConnection::class, fn (SyncBankConnection $job) => $job->bankConnection->is($this->connection));
});

it('refuses a wrong signature without queuing anything', function () {
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], secret: 'outro-segredo')->assertUnauthorized();
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], secret: null)->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('refuses a signature over a different body', function () {
    $timestamp = now()->getTimestamp();
    $signature = WebhookSignature::sign('segredo-de-teste', $timestamp, '{"event":"transactions.updated","connection_id":"outra"}');

    $this->call('POST', '/webhooks/bancos/demo', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SIGNATURE' => $signature,
    ], content: '{"event":"transactions.updated","connection_id":"fake-abc"}')->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('refuses replays older than five minutes and timestamps from the future', function () {
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], timestamp: now()->subMinutes(6)->getTimestamp())->assertUnauthorized();
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], timestamp: now()->addMinutes(6)->getTimestamp())->assertUnauthorized();
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], timestamp: now()->subMinutes(4)->getTimestamp())->assertStatus(202);

    Queue::assertPushed(SyncBankConnection::class, 1);
});

it('refuses every webhook of a provider without a configured secret', function () {
    config(['banking.providers.demo.webhook_secret' => null]);

    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], secret: '')->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('answers 404 for a provider that is not configured', function () {
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'], provider: 'nao-existe')->assertNotFound();
});

it('acknowledges unknown connections without revealing anything', function () {
    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-nao-existe'])->assertStatus(202);

    Queue::assertNothingPushed();
});

it('validates the payload once the signature is good', function () {
    webhook(['event' => 'transactions.updated'])->assertStatus(422)->assertJsonValidationErrors('connection_id');
});

it('disconnects when the person revokes the consent at the bank', function () {
    webhook(['event' => 'consent.revoked', 'connection_id' => 'fake-abc'])->assertStatus(202);

    expect($this->connection->fresh()->status)->toBe(ConnectionStatus::Disconnected);

    webhook(['event' => 'transactions.updated', 'connection_id' => 'fake-abc'])->assertStatus(202);

    Queue::assertNothingPushed();
});

it('needs no session or CSRF token', function () {
    expect(app('router')->getRoutes()->getByName('webhooks.banking')->gatherMiddleware())->not->toContain('web');
});
