<?php

namespace App\Livewire\Imports;

use App\Finance\InvalidEntry;
use App\Import\CsvMapping;
use App\Import\CsvParser;
use App\Import\OfxParser;
use App\Import\PreviewRow;
use App\Import\StatementImporter;
use App\Import\StatementLine;
use App\Import\StatementParseError;
use App\Import\StatementReader;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Models\Account;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Upload → (map CSV columns) → preview with duplicates flagged → confirm. The file is
 * parsed again on confirm, so what gets written never depends on state the browser held.
 */
class ImportStatement extends Component
{
    use ForgetsErrorsOfEditedFields;
    use ShowsFeedback;
    use WithFileUploads;

    public string $accountId = '';

    public ?TemporaryUploadedFile $file = null;

    /** upload | mapping | preview */
    public string $step = 'upload';

    public string $format = '';

    /** @var list<string> */
    public array $columns = [];

    /** @var list<list<string>> */
    public array $sample = [];

    public bool $hasHeader = true;

    public string $dateColumn = '';

    public string $descriptionColumn = '';

    public string $amountColumn = '';

    /** @var list<array{key: string, date: string, description: string, amount: int, duplicate: bool, dismissed: bool, recorded: bool, category: string|null, card: string|null, joins: array{account: string, category: string|null, credit: bool}|null}> */
    public array $rows = [];

    /**
     * Card payments that become one transfer with the other side already here (the expense of
     * the bank account, or the payment in the card's statement), by import key: all of them
     * unless the person unticks one, which then stays as it is on both sides.
     *
     * @var array<mixed>
     */
    public array $join = [];

    /**
     * The other side shown for each of those payments (expense of the bank account or payment
     * in the card), by import key: only that one is joined, whatever a sync brought meanwhile.
     *
     * @var array<string, int>
     */
    #[Locked]
    public array $joinIds = [];

    public function updatedFile(): void
    {
        $this->resetErrorBag();
        [$this->step, $this->rows] = ['upload', []];

        $this->validate(
            ['file' => ['required', 'file', 'max:2048', 'extensions:ofx,csv,txt']],
            [
                'file.max' => 'O arquivo pode ter no máximo 2 MB.',
                'file.extensions' => 'Envie um arquivo .ofx ou .csv.',
                'file.*' => 'Escolha um arquivo de extrato.',
            ],
        );

        $content = $this->content();

        if (OfxParser::looksLikeOfx($content)) {
            $this->format = 'ofx';

            return;
        }

        $this->format = 'csv';
        $rows = app(CsvParser::class)->rows($content, limit: 6);
        $width = $rows === [] ? 0 : max(array_map('count', $rows));
        $this->columns = array_map(fn (int $i) => $rows[0][$i] ?? 'Coluna '.($i + 1), range(0, max($width - 1, 0)));
        $this->sample = $rows;
        $this->guessColumns();
        $this->step = 'mapping';
    }

    public function updatedHasHeader(): void
    {
        $this->columns = array_map(
            fn (int $i) => $this->hasHeader ? ($this->sample[0][$i] ?? 'Coluna '.($i + 1)) : 'Coluna '.($i + 1),
            array_keys($this->columns),
        );
    }

    public function analyze(StatementImporter $importer): void
    {
        $account = $this->account();

        if ($account === null || ($lines = $this->lines($account)) === null) {
            return;
        }

        try {
            $preview = $importer->preview($account, $lines);
        } catch (StatementParseError $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $names = $this->user()->categories()->pluck('name', 'id');
        $accounts = $this->user()->accounts()->pluck('name', 'id');

        $this->rows = array_map(fn (PreviewRow $row) => [
            'key' => $row->key,
            'date' => $row->line->date->toDateString(),
            'description' => $row->line->description,
            'amount' => $row->line->amount->cents,
            'duplicate' => $row->duplicate,
            'dismissed' => $row->dismissed,
            'recorded' => $row->recordedId !== null,
            'category' => $row->categoryId !== null ? $names[$row->categoryId] ?? null : null,
            'card' => $row->payment !== null ? $accounts[$row->payment->cardId] ?? null : null,
            'joins' => $row->joins === null ? null : [
                'account' => (string) ($accounts[$row->joins->account_id] ?? ''),
                'category' => $row->joins->category_id !== null ? $names[$row->joins->category_id] ?? null : null,
                'credit' => $row->payment !== null,
            ],
        ], $preview);
        $this->joinIds = [];

        foreach ($preview as $row) {
            if ($row->joins !== null) {
                $this->joinIds[$row->key] = $row->joins->id;
            }
        }

        $this->join = array_keys($this->joinIds);
        $this->step = 'preview';
    }

    public function confirm(StatementImporter $importer): void
    {
        $account = $this->account();

        if ($account === null || ($lines = $this->lines($account)) === null || $this->file === null) {
            return;
        }

        try {
            $batch = $importer->import($this->user(), $account, $lines, $this->file->getClientOriginalName(), $this->format, $this->confirmedJoins());
        } catch (StatementParseError $e) {
            $this->addError('file', $e->getMessage());

            return;
        } catch (InvalidEntry $e) {
            // An amount problem comes from a line of the file, not from the chosen account.
            $e->field === 'amount'
                ? $this->addError('file', 'Uma linha do arquivo foi recusada: '.$e->getMessage())
                : $this->addError('accountId', $e->getMessage());

            return;
        }

        $this->restart();
        $payments = $batch->payments_count === 0 ? '' : ($batch->payments_count === 1
            ? ' (1 como pagamento de fatura, transferido para o cartão)'
            : " ({$batch->payments_count} como pagamento de fatura, transferidos para o cartão)");
        $this->say($batch->imported_count === 0
            ? 'Nada novo: os lançamentos deste arquivo já estavam na conta ou foram excluídos por você.'
            : "{$batch->imported_count} ".($batch->imported_count === 1 ? 'lançamento importado' : 'lançamentos importados')
                ." em {$account->name}{$payments}".($batch->skipped_count > 0 ? ", {$batch->skipped_count} ignorados (já existiam, foram excluídos por você ou não têm valor)." : '.'));
    }

    /** @return array<string, int> */
    private function confirmedJoins(): array
    {
        $ticked = array_filter($this->join, fn (mixed $key): bool => is_string($key));

        return array_intersect_key($this->joinIds, array_flip($ticked));
    }

    public function back(): void
    {
        $this->step = $this->format === 'csv' ? 'mapping' : 'upload';
        [$this->rows, $this->join, $this->joinIds] = [[], [], []];
    }

    public function restart(): void
    {
        $this->file?->delete();
        $this->reset('file', 'step', 'format', 'columns', 'sample', 'hasHeader', 'dateColumn', 'descriptionColumn', 'amountColumn', 'rows', 'join', 'joinIds');
        $this->resetErrorBag();
    }

    public function render(): View
    {
        $user = $this->user();
        $new = array_filter($this->rows, fn (array $row) => ! $row['duplicate']);

        return view('livewire.imports.import-statement', [
            'accounts' => $user->accounts()->whereNull('archived_at')->orderBy('name')->get(),
            'batches' => $user->importBatches()->with('account:id,name')->latest()->limit(8)->get(),
            'newCount' => count($new),
            'newTotal' => Money::fromCents(array_sum(array_column($new, 'amount'))),
            // What the person will see go in as transfers, not as income or expenses.
            'paymentsCount' => count(array_filter($new, fn (array $row): bool => $row['joins'] !== null ? in_array($row['key'], $this->join, true) : $row['card'] !== null)),
        ]);
    }

    /**
     * @return list<StatementLine>|null
     */
    private function lines(Account $account): ?array
    {
        if ($this->file === null) {
            $this->addError('file', 'Escolha um arquivo de extrato.');

            return null;
        }

        try {
            if ($this->format === 'ofx') {
                return app(StatementReader::class)->ofx($account, $this->content());
            }

            $this->validate(
                [
                    'dateColumn' => ['required', 'integer', 'min:0'],
                    'descriptionColumn' => ['required', 'integer', 'min:0', 'different:dateColumn'],
                    'amountColumn' => ['required', 'integer', 'min:0', 'different:dateColumn', 'different:descriptionColumn'],
                ],
                ['*.required' => 'Escolha a coluna.', '*.different' => 'Cada informação precisa vir de uma coluna diferente.', '*' => 'Escolha uma coluna válida.'],
            );

            return app(CsvParser::class)->parse($this->content(), new CsvMapping(
                date: (int) $this->dateColumn,
                description: (int) $this->descriptionColumn,
                amount: (int) $this->amountColumn,
                hasHeader: $this->hasHeader,
            ));
        } catch (StatementParseError $e) {
            $this->addError('file', $e->getMessage());

            return null;
        }
    }

    private function account(): ?Account
    {
        $this->validate(['accountId' => ['required']], ['accountId.required' => 'Escolha a conta do extrato.']);

        $account = $this->user()->accounts()->whereNull('archived_at')->find((int) $this->accountId);

        if ($account === null) {
            $this->addError('accountId', 'Escolha uma das suas contas ativas.');
        }

        return $account;
    }

    /**
     * Picks the columns whose header looks like a date, a description and an amount.
     */
    private function guessColumns(): void
    {
        $patterns = [
            'dateColumn' => '/^data|date/i',
            'descriptionColumn' => '/descri|hist|lan[cç]amento|memo|estabelecimento|title/iu',
            'amountColumn' => '/^valor|amount|value|quantia/i',
        ];

        foreach ($patterns as $property => $pattern) {
            foreach ($this->columns as $index => $label) {
                if (preg_match($pattern, $label) === 1) {
                    $this->{$property} = (string) $index;

                    break;
                }
            }
        }
    }

    private function content(): string
    {
        return (string) $this->file?->get();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
