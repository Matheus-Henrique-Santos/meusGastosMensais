<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 5;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * `login` takes the e-mail or the user name.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'login.required' => 'Informe o seu e-mail ou usuário.',
            'password.required' => 'Informe a sua senha.',
        ];
    }

    /**
     * Attempt the login, throttled per login + IP so one attacker cannot lock
     * a user out from everywhere and one IP cannot brute force many accounts quietly.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $key = $this->throttleKey();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            event(new Lockout($this));

            throw ValidationException::withMessages([
                'login' => 'Muitas tentativas. Tente novamente em '.RateLimiter::availableIn($key).' segundos.',
            ]);
        }

        if (! Auth::attempt($this->credentials(), $this->boolean('remember'))) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages(['login' => 'Usuário, e-mail ou senha incorretos.']);
        }

        RateLimiter::clear($key);
    }

    /**
     * An "@" means e-mail. Anything else is a user name, matched without regard to
     * case: the stored spelling is looked up first so the attempt itself stays a plain
     * equality on the column.
     *
     * @return array{email?: string, username?: string, password: string}
     */
    private function credentials(): array
    {
        $login = $this->string('login')->toString();
        $password = $this->string('password')->toString();

        if (str_contains($login, '@')) {
            return ['email' => $login, 'password' => $password];
        }

        $username = User::query()->whereRaw('lower(username) = ?', [$login])->value('username');

        return ['username' => is_string($username) ? $username : $login, 'password' => $password];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('login'))) {
            $this->merge(['login' => mb_strtolower(trim($this->input('login')))]);
        }
    }

    private function throttleKey(): string
    {
        return Str::transliterate($this->string('login')->toString().'|'.$this->ip());
    }
}
