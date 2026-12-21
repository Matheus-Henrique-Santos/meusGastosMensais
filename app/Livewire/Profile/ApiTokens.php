<?php

namespace App\Livewire\Profile;

use App\Api\IssueApiToken;
use App\Enums\ApiAbility;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Personal API tokens: each one with a name, explicit abilities and an expiry. The secret
 * is shown once, right after creation; only its hash is stored.
 */
class ApiTokens extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public string $name = '';

    /** @var list<string> */
    public array $abilities = [];

    public string $expiresInDays = '90';

    public ?string $plainToken = null;

    public function create(IssueApiToken $issue): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:60'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(ApiAbility::values())],
            'expiresInDays' => ['nullable', Rule::in(array_map('strval', IssueApiToken::EXPIRY_DAYS))],
        ], [
            'name.*' => 'Dê um nome ao token (até 60 caracteres), como "Planilha" ou "Script de backup".',
            'abilities.required' => 'Escolha ao menos uma permissão.',
            'abilities.*' => 'Escolha permissões da lista.',
            'expiresInDays.*' => 'Escolha uma validade da lista.',
        ]);

        $token = $issue->handle(
            $this->user(),
            $this->name,
            array_map(fn (string $value): ApiAbility => ApiAbility::from($value), $this->abilities),
            $this->expiresInDays !== '' ? (int) $this->expiresInDays : null,
        );

        $this->plainToken = $token->plainTextToken;
        $this->say("Token \"{$token->accessToken->name}\" criado. Copie agora: ele não será exibido de novo.");
        $this->reset('name', 'abilities');
    }

    public function dismissToken(): void
    {
        $this->plainToken = null;
    }

    public function revoke(int $id): void
    {
        $token = $this->user()->tokens()->findOrFail($id);
        $token->delete();

        $this->plainToken = null;
        $this->say("Token \"{$token->name}\" revogado. Chamadas com ele passam a receber 401.");
    }

    public function render(): View
    {
        return view('livewire.profile.api-tokens', [
            'tokens' => $this->user()->tokens()->latest('id')->get(),
            'options' => ApiAbility::cases(),
            'expiries' => IssueApiToken::EXPIRY_DAYS,
        ]);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
