<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;

/**
 * Looks the account up and e-mails the link away from the request, so that an unknown
 * e-mail is answered not only with the same words but in the same time. Encrypted, so the
 * e-mail typed (which may not be anyone's) is not left readable in the jobs table.
 */
final class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $email) {}

    /** Unknown e-mails and repeated requests within a minute end here, in silence. */
    public function handle(): void
    {
        Password::sendResetLink(['email' => $this->email]);
    }
}
