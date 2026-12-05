<?php

namespace App\Api;

use App\Enums\ApiAbility;
use App\Models\User;
use InvalidArgumentException;
use Laravel\Sanctum\NewAccessToken;

/**
 * Creates a personal access token with explicit abilities and, optionally, an expiry.
 * The plain secret exists only in the returned object; the database keeps its hash.
 */
final class IssueApiToken
{
    public const EXPIRY_DAYS = [30, 90, 365];

    /**
     * @param  list<ApiAbility>  $abilities
     */
    public function handle(User $user, string $name, array $abilities, ?int $expiresInDays): NewAccessToken
    {
        $name = trim($name);

        if ($name === '' || $abilities === []) {
            throw new InvalidArgumentException('An API token needs a name and at least one ability.');
        }

        if ($expiresInDays !== null && ! in_array($expiresInDays, self::EXPIRY_DAYS, true)) {
            throw new InvalidArgumentException('Tokens expire in one of: '.implode(', ', self::EXPIRY_DAYS).' days.');
        }

        $values = array_values(array_unique(array_map(fn (ApiAbility $ability): string => $ability->value, $abilities)));

        return $user->createToken($name, $values, $expiresInDays !== null ? now()->addDays($expiresInDays) : null);
    }
}
