<?php

namespace App\Livewire\Recurring;

use App\Finance\RecurringGenerator;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\RecurringForm;
use App\Models\RecurringTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Fixed bills and income. Saving writes the upcoming entries right away, so they show in
 * the month without waiting for the nightly run.
 */
class RecurringManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public RecurringForm $form;

    public bool $showModal = false;

    public function create(): void
    {
        $this->form->blank();
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $this->form->edit($this->findAuthorized($id, 'update'));
        $this->showModal = true;
    }

    public function save(RecurringGenerator $generator): void
    {
        if ($this->form->recurring !== null) {
            Gate::authorize('update', $this->form->recurring);
        }

        $isNew = $this->form->recurring === null;

        DB::transaction(function () use ($generator, $isNew): void {
            $recurring = $this->form->persist($this->user());

            $isNew
                ? $generator->generate($recurring, CarbonImmutable::today())
                : $generator->regenerate($recurring, CarbonImmutable::today());
        });

        $this->closeModal();
        $this->say($isNew
            ? 'Recorrência criada; os próximos 30 dias já estão nos lançamentos.'
            : 'Recorrência atualizada; os lançamentos pendentes a partir de hoje foram refeitos.');
    }

    public function delete(int $id, RecurringGenerator $generator): void
    {
        $recurring = $this->findAuthorized($id, 'delete');

        DB::transaction(function () use ($recurring, $generator): void {
            $generator->discardUpcoming($recurring, CarbonImmutable::today());
            $recurring->delete();
        });

        $this->say("Recorrência \"{$recurring->description}\" excluída. O que já passou continua nos lançamentos.");
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->form->blank();
    }

    public function render(): View
    {
        $user = $this->user();

        return view('livewire.recurring.recurring-manager', [
            'recurrences' => $user->recurringTransactions()
                ->with(['account:id,name,archived_at', 'category:id,parent_id,name', 'category.parent:id,name'])
                ->orderBy('description')
                ->get(),
            'today' => CarbonImmutable::today(),
            'accounts' => $user->accounts()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'categories' => $user->categories()
                ->where('kind', $this->form->type)
                ->whereNull('parent_id')
                ->with(['children' => fn ($query) => $query->orderBy('name')])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function updatedForm(mixed $value, string $key): void
    {
        if ($key === 'type') {
            $this->form->categoryId = '';
        }
    }

    private function findAuthorized(int $id, string $ability): RecurringTransaction
    {
        $recurring = RecurringTransaction::query()->findOrFail($id);
        Gate::authorize($ability, $recurring);

        return $recurring;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
