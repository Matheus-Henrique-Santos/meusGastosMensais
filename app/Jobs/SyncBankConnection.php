<?php

namespace App\Jobs;

use App\Banking\BankSync;
use App\Models\BankConnection;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Syncs one connection in the background. Unique per connection, so a burst of
 * webhooks, or a click on "sincronizar" while one is queued, runs it only once.
 */
class SyncBankConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 600;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public BankConnection $bankConnection) {}

    public function uniqueId(): string
    {
        return (string) $this->bankConnection->id;
    }

    public function handle(BankSync $sync): void
    {
        $sync->sync($this->bankConnection);
    }
}
