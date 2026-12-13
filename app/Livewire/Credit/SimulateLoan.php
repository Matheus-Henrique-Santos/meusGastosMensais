<?php

namespace App\Livewire\Credit;

use App\Credit\CreditUnavailable;
use App\Credit\InvalidLoan;
use App\Credit\LoanInstallment;
use App\Credit\LoanMethod;
use App\Credit\LoanRequest;
use App\Credit\LoanSimulator;
use App\Credit\MonthlyIncome;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\User;
use App\Rules\ValidMoney;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * "Can I afford this loan?": the schedule (Price or SAC), what it costs in total and how
 * much of the monthly income the heaviest installment takes, with a warning above 30%.
 * The schedule comes from App\Credit\LoanSimulator (local or motor-credito, with IOF
 * and CET). Nothing is saved.
 */
class SimulateLoan extends Component
{
    use ShowsFeedback;

    /** Above this share of the income an installment is a warning sign (a common bank limit). */
    public const COMMITMENT_LIMIT = 0.30;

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
    public ?array $result = null;

    public function mount(): void
    {
        $this->firstDueDate = CarbonImmutable::today()->addMonthNoOverflow()->toDateString();
        $this->income = app(MonthlyIncome::class)->average($this->user())?->toInput() ?? '';
    }

    public function simulate(): void
    {
        $today = CarbonImmutable::today();

        $this->validate([
            'principal' => ['required', new ValidMoney, function (string $attribute, mixed $value, Closure $fail): void {
                $cents = Money::tryParse((string) $value)?->cents ?? 0;

                if ($cents <= 0) {
                    $fail('Informe um valor maior que zero.');
                } elseif (ctype_digit($this->term) && $cents < (int) $this->term) {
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
            'firstDueDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString(), 'before_or_equal:'.$today->addYear()->toDateString()],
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

        $request = new LoanRequest(
            Money::parse($this->principal),
            (int) $this->term,
            (string) LoanRequest::rateFromPercent($this->rate),
            LoanMethod::from($this->method),
            CarbonImmutable::parse($this->firstDueDate)->startOfDay(),
        );

        try {
            $simulation = app(LoanSimulator::class)->simulate($request);
        } catch (InvalidLoan $invalid) {
            $this->result = null;

            foreach ($invalid->errors as $field => $message) {
                $this->addError($field, $message);
            }

            return;
        } catch (CreditUnavailable) {
            $this->result = null;
            $this->complain('O serviço de crédito não respondeu. Tente de novo em instantes.');

            return;
        }

        [$this->notice, $this->problem] = [null, null];
        $income = $this->income === '' ? null : Money::parse($this->income);

        $this->result = [
            'method' => $request->method->label(),
            'first' => $simulation->installments[0]->payment->format(),
            'last' => $simulation->installments[count($simulation->installments) - 1]->payment->format(),
            'largest' => $simulation->largestPayment()->format(),
            'total' => $simulation->totalPaid()->format(),
            'interest' => $simulation->totalInterest()->format(),
            'financed' => $simulation->financed->format(),
            'iof' => $simulation->iof?->format(),
            'released' => $simulation->released?->format(),
            'cetMonthly' => self::percent($simulation->cetMonthly),
            'cetYearly' => self::percent($simulation->cetYearly),
            'fromService' => $simulation->fromService,
            'fellBack' => $simulation->fellBack,
            'commitment' => $simulation->commitment($income),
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
            'limit' => self::COMMITMENT_LIMIT,
        ]);
    }

    /** "0.013180" → "1,318%". */
    private static function percent(?string $fraction): ?string
    {
        return $fraction === null ? null : number_format((float) $fraction * 100, 3, ',', '.').'%';
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
