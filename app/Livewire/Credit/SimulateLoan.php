<?php

namespace App\Livewire\Credit;

use App\Credit\CreditUnavailable;
use App\Credit\InvalidLoan;
use App\Credit\LoanInstallment;
use App\Credit\LoanMethod;
use App\Credit\LoanRequest;
use App\Credit\LoanSimulator;
use App\Credit\MonthlyIncome;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Can I afford this loan?": the schedule (Price or SAC), what it costs in total and how
 * much of the monthly income the heaviest installment takes, with a warning above 30%.
 * The schedule comes from App\Credit\LoanSimulator (local or motor-credito, with IOF
 * and CET). Nothing is saved.
 */
class SimulateLoan extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    /** Above this share of the income an installment is a warning sign (a common bank limit). */
    public const COMMITMENT_LIMIT = 0.30;

    /**
     * Simulations per person and minute: far more than anyone comparing offers by hand, and
     * a cap on how hard one open tab can hit motor-credito (or the CPU, with 420 months).
     */
    public const SIMULATIONS_PER_MINUTE = 30;

    public string $principal = '';

    public string $term = '12';

    public string $rate = '';

    public string $method = 'PRICE';

    public string $firstDueDate = '';

    public string $income = '';

    /**
     * The last schedule, as plain data so it survives Livewire round trips.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $result = null;

    /** Successful simulations on this page: a new number re-renders the result, which moves focus to it. */
    #[Locked]
    public int $runs = 0;

    public function mount(): void
    {
        $this->firstDueDate = CarbonImmutable::today()->addMonthNoOverflow()->toDateString();
        $this->income = app(MonthlyIncome::class)->average($this->user())?->toInput() ?? '';
    }

    public function simulate(): void
    {
        $today = CarbonImmutable::today();

        // Never leave an old schedule next to errors for different values.
        [$this->result, $this->notice, $this->problem] = [null, null, null];

        $key = 'loan-simulations:'.$this->user()->id;

        if (RateLimiter::tooManyAttempts($key, self::SIMULATIONS_PER_MINUTE)) {
            $seconds = max(1, RateLimiter::availableIn($key));
            $this->complain('Muitas simulações seguidas. Espere '.$seconds.($seconds === 1 ? ' segundo' : ' segundos').' e tente de novo.');

            return;
        }

        $this->validate([
            'principal' => ['required', new ValidMoney, function (string $attribute, mixed $value, Closure $fail): void {
                $cents = Money::tryParse((string) $value)->cents ?? 0;

                if ($cents <= 0) {
                    $fail('Informe um valor maior que zero.');
                } elseif (($term = filter_var(trim($this->term), FILTER_VALIDATE_INT)) !== false && $cents < $term) {
                    $fail('O valor precisa dar pelo menos 1 centavo por parcela.');
                }
            }],
            'term' => ['required', 'integer', 'between:1,'.LoanRequest::MAX_TERM_MONTHS],
            'rate' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (LoanRequest::rateFromPercent((string) $value) === null) {
                    $fail('Informe a taxa ao mês em %, de 0 a 20, como 1,99.');
                }
            }],
            'method' => ['required', Rule::enum(LoanMethod::class)],
            'firstDueDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString(), 'before_or_equal:'.$today->addYearNoOverflow()->toDateString()],
            'income' => ['nullable', new ValidMoney],
        ], [
            'principal.required' => 'Informe o valor do empréstimo.',
            'term.required' => 'Informe o prazo em meses.',
            'term.integer' => 'O prazo vai de 1 a 420 meses.',
            'term.between' => 'O prazo vai de 1 a 420 meses.',
            'rate.required' => 'Informe a taxa de juros ao mês.',
            'firstDueDate.required' => 'Informe o 1º vencimento.',
            'firstDueDate.date_format' => 'Informe uma data válida.',
            'firstDueDate.after_or_equal' => 'O 1º vencimento não pode ser antes de hoje.',
            'firstDueDate.before_or_equal' => 'O 1º vencimento pode ser no máximo daqui a um ano.',
        ]);

        // Only valid requests count: a typo should not cost a simulation.
        RateLimiter::hit($key);

        $request = new LoanRequest(
            Money::parse($this->principal),
            (int) trim($this->term),
            (string) LoanRequest::rateFromPercent($this->rate),
            LoanMethod::from($this->method),
            CarbonImmutable::parse($this->firstDueDate)->startOfDay(),
        );

        try {
            $simulation = app(LoanSimulator::class)->simulate($request);
        } catch (InvalidLoan $invalid) {
            foreach ($invalid->errors as $field => $message) {
                $this->addError($field, $message);
            }

            return;
        } catch (CreditUnavailable) {
            $this->complain('O serviço de crédito não respondeu. Tente de novo em instantes.');

            return;
        }

        $this->runs++;
        $income = $this->income === '' ? null : Money::parse($this->income);
        $commitment = $simulation->commitment($income);

        $this->result = [
            'summary' => $request->principal->format().' em '.$request->termMonths.'x a '.self::ratePercent($request->monthlyRate).' a.m.',
            'method' => $request->method->label(),
            'first' => $simulation->installments[0]->payment->format(),
            'last' => $simulation->installments[count($simulation->installments) - 1]->payment->format(),
            'largest' => $simulation->largestPayment()->format(),
            'total' => $simulation->totalPaid()->format(),
            'interest' => $simulation->totalInterest()->format(),
            'financed' => $simulation->financed->format(),
            'iof' => $simulation->iof?->format(),
            'released' => $simulation->released?->format(),
            'cetMonthly' => self::percent($simulation->cetMonthly, 3),
            'cetYearly' => self::percent($simulation->cetYearly, 3),
            'fromService' => $simulation->fromService,
            'fellBack' => $simulation->fellBack,
            // Rounded as shown, so "30,0%" never comes with "acima de 30%".
            'commitment' => $commitment === null ? null : round($commitment * 100, 1),
            'installments' => array_map(fn (LoanInstallment $i) => [
                $i->number,
                $i->dueDate->format('d/m/Y'),
                $i->payment->format(),
                $i->interest->format(),
                $i->amortization->format(),
                $i->balance->format(),
            ], $simulation->installments),
        ];
    }

    public function render(): View
    {
        return view('livewire.credit.simulate-loan', [
            'methods' => LoanMethod::cases(),
            'limit' => self::COMMITMENT_LIMIT * 100,
            'minDue' => CarbonImmutable::today()->toDateString(),
            'maxDue' => CarbonImmutable::today()->addYearNoOverflow()->toDateString(),
        ]);
    }

    /** "0.013180" → "1,318%" (3 decimals); "0.0199" → "1,99%" (2). */
    private static function percent(?string $fraction, int $decimals): ?string
    {
        return $fraction === null ? null : number_format((float) $fraction * 100, $decimals, ',', '.').'%';
    }

    /** "0.019875" → "1,9875%", "0.01" → "1%": the rate as typed, without rounding. */
    private static function ratePercent(string $fraction): string
    {
        $percent = rtrim(rtrim(bcmul($fraction, '100', 4), '0'), '.');

        return str_replace('.', ',', $percent === '' ? '0' : $percent).'%';
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
