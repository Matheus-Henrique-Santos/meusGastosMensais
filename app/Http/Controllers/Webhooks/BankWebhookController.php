<?php

namespace App\Http\Controllers\Webhooks;

use App\Banking\BankingManager;
use App\Banking\WebhookSignature;
use App\Enums\ConnectionStatus;
use App\Http\Controllers\Controller;
use App\Jobs\SyncBankConnection;
use App\Models\BankConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Notifications from an aggregator. The signature is checked over the raw body before
 * anything is parsed, and the work itself is only queued: the provider gets a fast
 * 202 and retries are harmless because syncing is idempotent. Unknown connections are
 * acknowledged too, so the response never tells a caller which ids exist.
 */
class BankWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, BankingManager $banking): JsonResponse
    {
        abort_unless($banking->has($provider), 404);

        $secret = $banking->webhookSecret($provider);
        $valid = $secret !== null && WebhookSignature::verify(
            $secret,
            (string) $request->header('X-Timestamp'),
            $request->getContent(),
            (string) $request->header('X-Signature'),
            now()->getTimestamp(),
        );

        if (! $valid) {
            return response()->json(['message' => 'Assinatura inválida.'], 401);
        }

        $validator = Validator::make($request->json()->all(), [
            'event' => ['required', 'string', 'max:60'],
            'connection_id' => ['required', 'string', 'max:120'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Payload inválido.', 'errors' => $validator->errors()], 422);
        }

        /** @var array{event: string, connection_id: string} $payload */
        $payload = $validator->validated();

        $connection = BankConnection::query()
            ->where('provider', $provider)
            ->where('external_id', $payload['connection_id'])
            ->first();

        if ($connection !== null && $connection->status->syncs()) {
            match ($payload['event']) {
                'transactions.updated' => SyncBankConnection::dispatch($connection),
                'consent.revoked' => $connection->forceFill(['status' => ConnectionStatus::Disconnected])->save(),
                default => null,
            };
        }

        return response()->json(['status' => 'accepted'], 202);
    }
}
