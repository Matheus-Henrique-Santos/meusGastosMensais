<?php

namespace App\Livewire\Categories;

use App\Enums\CategoryKind;
use App\Livewire\Concerns\ForgetsErrorsOfEditedFields;
use App\Livewire\Concerns\ShowsFeedback;
use App\Livewire\Forms\CategoryForm;
use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Income and expense categories side by side, each parent with its subcategories.
 */
class CategoryManager extends Component
{
    use ForgetsErrorsOfEditedFields, ShowsFeedback;

    public CategoryForm $form;

    public bool $showModal = false;

    public function create(string $kind = 'expense', ?int $parentId = null): void
    {
        $parent = $parentId !== null ? $this->findAuthorized($parentId, 'update') : null;

        $this->form->blank((CategoryKind::tryFrom($kind) ?? CategoryKind::Expense)->value, $parent);
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $this->form->edit($this->findAuthorized($id, 'update'));
        $this->showModal = true;
    }

    public function save(): void
    {
        if ($this->form->category !== null) {
            Gate::authorize('update', $this->form->category);
        }

        $isNew = $this->form->category === null;
        $category = $this->form->persist($this->user());

        $this->closeModal();
        $this->say($isNew ? "Categoria \"{$category->name}\" criada." : "Categoria \"{$category->name}\" atualizada.");
    }

    public function delete(int $id): void
    {
        $category = $this->findAuthorized($id, 'delete');

        if ($category->children()->exists()) {
            $this->complain("Exclua ou mova as subcategorias de \"{$category->name}\" antes.");

            return;
        }

        $category->delete();
        $this->say("Categoria \"{$category->name}\" excluída.");
    }

    /**
     * A subcategory always has its parent's kind: keep the radio buttons honest.
     */
    public function updatedForm(mixed $value, string $key): void
    {
        if ($key !== 'parentId' || $this->form->parentId === '') {
            return;
        }

        $parent = $this->user()->categories()->whereNull('parent_id')->find((int) $this->form->parentId);

        if ($parent instanceof Category) {
            $this->form->kind = $parent->kind->value;
        }
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->form->blank();
    }

    public function render(): View
    {
        /** @var Collection<int, Category> $parents */
        $parents = $this->user()->categories()
            ->whereNull('parent_id')
            ->with(['children' => fn ($query) => $query->orderBy('name')])
            ->orderBy('name')
            ->get();

        $editingId = $this->form->category?->id;
        $editingHasChildren = $this->form->category !== null
            && $parents->firstWhere('id', $editingId)?->children->isNotEmpty();

        return view('livewire.categories.category-manager', [
            'groups' => collect(CategoryKind::cases())->mapWithKeys(fn (CategoryKind $kind) => [
                $kind->value => ['kind' => $kind, 'parents' => $parents->where('kind', $kind)->values()],
            ]),
            // Possible parents in the modal: top-level categories, never the one being edited.
            'parentOptions' => $parents->reject(fn (Category $parent) => $parent->id === $editingId),
            'editingHasChildren' => (bool) $editingHasChildren,
            'kinds' => CategoryKind::cases(),
        ]);
    }

    private function findAuthorized(int $id, string $ability): Category
    {
        $category = Category::query()->findOrFail($id);
        Gate::authorize($ability, $category);

        return $category;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
