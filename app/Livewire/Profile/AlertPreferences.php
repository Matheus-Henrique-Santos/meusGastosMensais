<?php

namespace App\Livewire\Profile;

use App\Enums\AlertChannel;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\User;
use App\Notifications\AlertRouting;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * How this member is warned when a budget reaches 80% or 100%: e-mail or WhatsApp.
 * WhatsApp needs a mobile number and the notifica-api driver; without the driver
 * the choice is kept and alerts keep going by e-mail.
 */
class AlertPreferences extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public string $channel = 'email';

    public string $phone = '';

    public function mount(): void
    {
        $user = $this->user();
        $this->channel = $user->alert_channel->value;
        $this->phone = $user->phone !== null ? self::format($user->phone) : '';
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $digits = preg_replace('/\D/', '', $this->phone) ?? '';
        $this->phone = $digits;

        $this->validate([
            'channel' => ['required', Rule::enum(AlertChannel::class)],
            'phone' => ['nullable', 'regex:/^[1-9]{2}\d{8,9}$/', Rule::requiredIf($this->channel === AlertChannel::WhatsApp->value)],
        ], [
            'channel.*' => 'Escolha e-mail ou WhatsApp.',
            'phone.required' => 'Informe o celular com DDD para receber pelo WhatsApp.',
            'phone.regex' => 'Informe o telefone com DDD, só números: ex. (11) 98765-4321.',
        ]);

        if ($this->channel === AlertChannel::WhatsApp->value && ! AlertRouting::isMobile($digits)) {
            $this->phone = self::format($digits);
            $this->addError('phone', 'WhatsApp precisa de um celular (DDD + 9 + oito dígitos).');

            return;
        }

        $user = $this->user();
        $user->forceFill([
            'alert_channel' => AlertChannel::from($this->channel),
            'phone' => $digits !== '' ? $digits : null,
        ])->save();

        $this->phone = $digits !== '' ? self::format($digits) : '';
        $this->say($this->channel === AlertChannel::WhatsApp->value && ! AlertRouting::usesNotifica()
            ? 'Preferência salva. O WhatsApp ainda não está ligado neste ambiente: os avisos seguem por e-mail até lá.'
            : 'Preferência salva.');
    }

    public function render(): View
    {
        return view('livewire.profile.alert-preferences', [
            'options' => AlertChannel::cases(),
            'whatsAppAvailable' => AlertRouting::usesNotifica(),
            'email' => $this->user()->email,
        ]);
    }

    /** 11987654321 → (11) 98765-4321; 1133334444 → (11) 3333-4444. */
    private static function format(string $digits): string
    {
        return strlen($digits) === 11
            ? sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 5), substr($digits, 7))
            : (strlen($digits) === 10 ? sprintf('(%s) %s-%s', substr($digits, 0, 2), substr($digits, 2, 4), substr($digits, 6)) : $digits);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
