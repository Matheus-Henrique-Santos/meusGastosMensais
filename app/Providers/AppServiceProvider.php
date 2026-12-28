<?php

namespace App\Providers;

use App\Credit\LoanSimulator;
use App\Credit\LocalLoanSimulator;
use App\Credit\MotorCreditoLoanSimulator;
use App\Import\ExtratoApiStatementReader;
use App\Import\LocalStatementReader;
use App\Import\StatementReader;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(StatementReader::class, fn (Application $app): StatementReader => config('imports.driver') === 'extrato-api'
            ? $app->make(ExtratoApiStatementReader::class)
            : $app->make(LocalStatementReader::class));

        $this->app->bind(LoanSimulator::class, fn (Application $app): LoanSimulator => config('credit.driver') === 'motor-credito'
            ? $app->make(MotorCreditoLoanSimulator::class)
            : $app->make(LocalLoanSimulator::class));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fail loudly in development on lazy loading, unknown attributes and silently discarded fills.
        Model::shouldBeStrict(! $this->app->isProduction());

        // @invalid('form.name') on a field: aria-invalid + aria-describedby pointing to its error message.
        // @invalid('form.name', 'hint-id'): the field's hint is always described too, before the error.
        Blade::directive('invalid', fn (string $arguments): string => "<?php echo \\App\\Support\\FieldError::attributes(\$errors ?? null, {$arguments}); ?>");

        // Creating accounts is cheap for bots: a few sign ups per visitor and minute is plenty.
        // API: per token, so one noisy script cannot starve the person's other integrations.
        RateLimiter::for('api', function (Request $request): Limit {
            $token = $request->user()?->currentAccessToken();

            return Limit::perMinute(60)->by($token instanceof PersonalAccessToken ? 'token:'.$token->getKey() : 'ip:'.$request->ip());
        });

        // The form request already limits each login + IP pair; this caps one IP trying
        // many different logins, which that key alone never notices.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by('login-ip:'.$request->ip()));

        RateLimiter::for('registration', fn (Request $request) => Limit::perMinute(3)->by((string) $request->ip()));

        // Asking for links sends e-mail; using them tries tokens.
        // Per IP and per e-mail typed, from any IP (keyed by an HMAC; with or without an account,
        // the same limit and the same 429), so many addresses cannot flood one inbox. A short
        // window: whoever spams someone's e-mail blocks that person's own request for at most
        // 10 minutes.
        RateLimiter::for('password-email', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';

            return [
                Limit::perMinute(5)->by((string) $request->ip()),
                Limit::perMinutes(10, 3)->by('email:'.hash_hmac('sha256', $email, (string) config('app.key'))),
            ];
        });
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));

        // Per account: the form asks for the current password, which must not be guessable there.
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinute(6)->by((string) $request->user()?->getAuthIdentifier()));
    }
}
