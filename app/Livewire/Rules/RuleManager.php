<?php

namespace App\Livewire\Rules;

use App\Finance\Categorizer;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\RuleForm;
use App\Models\CategorizationRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * The person's categorisation rules, in the order they are tried, plus "apply to
 * everything without a category". Opening /regras?lancamento=ID starts a new rule
 * from that entry.
 */
class RuleManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public RuleForm $form;

    public bool $showModal = false;

    public function mount(): void
    {
        $id = request()->integer('lancamento');

        if ($id <= 0) {
            return;
        }

        $transaction = Transaction::query()->findOrFail($id);
        Gate::authorize('view', $transaction);

        $this->form->fromTransaction($transaction);
        $this->showModal = true;
    }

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

    public function save(): void
    {
        if ($this->form->rule !== null) {
            Gate::authorize('update', $this->form->rule);
        }

        $isNew = $this->form->rule === null;
        $rule = $this->form->persist($this->user());

        $this->closeModal();
        $this->say(($isNew ? 'Regra criada' : 'Regra atualizada').": \"{$rule->contains}\".");
    }

    public function delete(int $id): void
    {
        $rule = $this->findAuthorized($id, 'delete');
        $rule->delete();

        $this->say("Regra excluída: \"{$rule->contains}\".");
    }

    public function apply(): void
    {
        $count = Categorizer::for($this->user())->applyToUncategorized();

        $this->say(match ($count) {
            0 => 'Nenhum lançamento sem categoria combinou com as regras.',
            1 => '1 lançamento foi categorizado.',
            default => "{$count} lançamentos foram categorizados.",
        });
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->form->blank();
    }

    public function render(): View
    {
        $user = $this->user();

        $rules = Categorizer::inOrder($user->categorizationRules()
            ->with(['category:id,parent_id,name,kind', 'category.parent:id,name', 'account:id,name'])
            ->get());

        return view('livewire.rules.rule-manager', [
            'rules' => $rules,
            'uncategorized' => Transaction::query()->where('user_id', $user->id)->whereNull('category_id')->whereNull('transfer_id')->count(),
            'categories' => $user->categories()->whereNull('parent_id')->with(['children' => fn ($query) => $query->orderBy('name')])->orderBy('kind')->orderBy('name')->get(),
            'accounts' => $user->accounts()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function findAuthorized(int $id, string $ability): CategorizationRule
    {
        $rule = CategorizationRule::query()->findOrFail($id);
        Gate::authorize($ability, $rule);

        return $rule;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
