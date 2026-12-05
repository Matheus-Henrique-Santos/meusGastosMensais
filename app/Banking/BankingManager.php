<?php

namespace App\Banking;

use Illuminate\Contracts\Container\Container;

/**
 * Resolves the driver and webhook secret of each configured provider (config/banking.php).
 * A provider missing from the config does not exist as far as the app is concerned.
 */
class BankingManager
{
    public function __construct(private readonly Container $container) {}

    public function has(string $provider): bool
    {
        return is_array(config("banking.providers.{$provider}"));
    }

    public function driver(string $provider): BankAggregator
    {
        $class = config("banking.providers.{$provider}.driver");

        if (! $this->has($provider) || ! is_string($class)) {
            throw UnknownProvider::named($provider);
        }

        $driver = $this->container->make($class);

        if (! $driver instanceof BankAggregator) {
            throw UnknownProvider::named($provider);
        }

        return $driver;
    }

    public function label(string $provider): string
    {
        $label = config("banking.providers.{$provider}.label");

        return is_string($label) ? $label : $provider;
    }

    /**
     * Null when no secret is configured: webhooks of that provider are then refused.
     */
    public function webhookSecret(string $provider): ?string
    {
        $secret = config("banking.providers.{$provider}.webhook_secret");

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        $providers = config('banking.providers');

        return is_array($providers) ? array_values(array_map('strval', array_keys($providers))) : [];
    }
}
