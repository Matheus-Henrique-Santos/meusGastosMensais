<?php

use App\Enums\AlertChannel;
use App\Enums\HouseholdRole;
use App\Models\User;
use App\Notifications\BudgetThresholdReached;
use App\Notifications\Channels\NotificaApiChannel;
use App\Notifications\Channels\NotificaDelivery;
use App\Notifications\Channels\NotificaRejected;
use App\Notifications\Channels\NotificaThrottled;
use App\Notifications\HouseholdInvitationSent;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'alerts.driver' => 'notifica-api',
        'alerts.notifica_api.url' => 'https://notifica.test',
        'alerts.notifica_api.key' => 'nt_test_key',
        'alerts.notifica_api.retry_sleep_ms' => 0,
    ]);
    $this->user = User::factory()->create([
        'email' => 'bia@example.com',
        'phone' => '11987654321',
        'alert_channel' => AlertChannel::WhatsApp,
    ]);
    $this->notification = new BudgetThresholdReached('Alimentação', '2026-12', 80, 8000, 10000);
    $this->notification->id = 'fixed-id';
});

/** Runs the queued send of the notifica-api channel the way the worker does, middleware included. */
function deliverQueued(User $user, object $notification): SendQueuedNotifications
{
    $job = (new SendQueuedNotifications($user, $notification, [NotificaApiChannel::class]))->withFakeQueueInteractions();

    foreach ($notification->middleware($user, NotificaApiChannel::class) as $middleware) {
        $middleware->handle($job, fn (SendQueuedNotifications $job) => $job->handle(app(ChannelManager::class)));
    }

    return $job;
}

it('wraps only the notifica-api channel in the delivery middleware', function () {
    expect($this->notification->middleware($this->user, NotificaApiChannel::class))->toEqual([new NotificaDelivery])
        ->and($this->notification->middleware($this->user, 'mail'))->toBe([])
        ->and($this->notification->middleware($this->user, 'database'))->toBe([])
        ->and((new HouseholdInvitationSent('Casa', 'Ana', HouseholdRole::Member, 'tok'))->middleware($this->user, NotificaApiChannel::class))->toEqual([new NotificaDelivery]);
});

/**
 * An error exactly as notifica-api writes it: RFC 9457 problem+json with the stable
 * "code" at the top level (internal/httpapi/problem.go).
 *
 * @param  array<string, string>  $headers
 */
function notificaProblem(int $status, string $code, string $detail = '', array $headers = []): PromiseInterface
{
    return Http::response(
        ['type' => 'about:blank', 'title' => 'Unprocessable Entity', 'status' => $status, 'code' => $code, 'detail' => $detail],
        $status,
        ['Content-Type' => 'application/problem+json'] + $headers,
    );
}

it('reads the error code where notifica-api puts it (problem+json "code")', function () {
    Http::fake(['notifica.test/v1/messages' => notificaProblem(422, 'unknown_template', 'template budget_alert não existe')]);

    expect(fn () => (new NotificaApiChannel)->send($this->user, $this->notification))
        ->toThrow(NotificaRejected::class, 'notifica-api recusou a mensagem (422 unknown_template).');
});

it('fails a refused message at once, without retrying it', function () {
    Http::fake(['notifica.test/v1/messages' => notificaProblem(422, 'invalid_recipient', 'Número +5511987654321 inválido')]);

    $job = deliverQueued($this->user, $this->notification);

    $job->assertFailed();
    $job->assertNotReleased();
    Http::assertSentCount(1);
});

it('keeps the recipient and the response body out of the failure', function () {
    Http::fake(['notifica.test/v1/messages' => notificaProblem(422, 'invalid_recipient', 'Número +5511987654321 inválido')]);

    try {
        (new NotificaApiChannel)->send($this->user, $this->notification);
        $this->fail('Expected NotificaRejected.');
    } catch (NotificaRejected $exception) {
        expect($exception->getMessage())->toBe('notifica-api recusou a mensagem (422 invalid_recipient).')
            ->not->toContain('11987654321')
            ->not->toContain('bia@example.com')
            ->and($exception->status)->toBe(422);
    }
});

it('drops an error code that is not a plain identifier', function () {
    Http::fake(['notifica.test/v1/messages' => notificaProblem(400, 'bad <+5511987654321>')]);

    expect(fn () => (new NotificaApiChannel)->send($this->user, $this->notification))
        ->toThrow(NotificaRejected::class, 'notifica-api recusou a mensagem (400).');
});

it('puts a throttled message back on the queue for the time Retry-After asks', function () {
    Http::fake(['notifica.test/v1/messages' => notificaProblem(429, 'rate_limited', headers: ['Retry-After' => '120'])]);

    $job = deliverQueued($this->user, $this->notification);

    $job->assertReleased(delay: 120);
    $job->assertNotFailed();
    Http::assertSentCount(1);
});

it('releases a 408 with the default wait when there is no Retry-After', function () {
    Http::fake(['notifica.test/v1/messages' => Http::response('', 408)]);

    $job = deliverQueued($this->user, $this->notification);

    $job->assertReleased(delay: NotificaThrottled::DEFAULT_WAIT_SECONDS);
    $job->assertNotFailed();
});

it('reads Retry-After as seconds or HTTP date, within one second and one hour', function () {
    CarbonImmutable::setTestNow('2026-12-06 12:00:00 UTC');

    expect(NotificaThrottled::secondsFrom('45'))->toBe(45)
        ->and(NotificaThrottled::secondsFrom('0'))->toBe(1)
        ->and(NotificaThrottled::secondsFrom('86400'))->toBe(NotificaThrottled::MAX_WAIT_SECONDS)
        ->and(NotificaThrottled::secondsFrom('Sun, 06 Dec 2026 12:05:00 GMT'))->toBe(300)
        ->and(NotificaThrottled::secondsFrom('Sun, 06 Dec 2026 11:00:00 GMT'))->toBe(1)
        ->and(NotificaThrottled::secondsFrom('soon'))->toBe(NotificaThrottled::DEFAULT_WAIT_SECONDS)
        ->and(NotificaThrottled::secondsFrom(null))->toBe(NotificaThrottled::DEFAULT_WAIT_SECONDS);

    CarbonImmutable::setTestNow();
});

it('leaves 5xx to the worker retries, without the body in the error', function () {
    Http::fake(['notifica.test/v1/messages' => Http::response('upstream bia@example.com down', 503)]);

    $run = fn () => deliverQueued($this->user, $this->notification);

    expect($run)->toThrow(RuntimeException::class, 'notifica-api indisponível (503).');
    Http::assertSentCount(3);
});
