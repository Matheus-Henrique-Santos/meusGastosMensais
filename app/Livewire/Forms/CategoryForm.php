<?php

namespace App\Livewire\Forms;

use App\Enums\CategoryKind;
use App\Exceptions\InvalidCategoryTree;
use App\Models\Category;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Form;

class CategoryForm extends Form
{
    public ?Category $category = null;

    public string $name = '';

    public string $kind = 'expense';

    /** Empty string means "top-level category". */
    public string $parentId = '';

    public function edit(Category $category): void
    {
        $this->resetErrorBag();
        $this->category = $category;
        $this->name = $category->name;
        $this->kind = $category->kind->value;
        $this->parentId = (string) $category->parent_id;
    }

    public function blank(string $kind = 'expense', ?Category $parent = null): void
    {
        $this->resetErrorBag();
        $this->reset();
        $this->kind = $parent !== null ? $parent->kind->value : $kind;
        $this->parentId = (string) $parent?->id;
    }

    public function persist(User $owner): Category
    {
        $this->name = trim($this->name);

        $this->validate();

        $category = $this->category ?? new Category;
        $category->user()->associate($owner);
        $category->parent_id = $this->parentId === '' ? null : (int) $this->parentId;
        $category->fill(['name' => $this->name, 'kind' => CategoryKind::from($this->kind)]);

        try {
            $category->save();
        } catch (InvalidCategoryTree $e) {
            throw ValidationException::withMessages(['form.parentId' => $e->getMessage()]);
        }

        return $category;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $ownerId = $this->category?->user_id ?? auth()->id();
        $parentId = $this->parentId === '' ? null : (int) $this->parentId;

        return [
            // Same name allowed under different parents ("Outros" in several groups), never twice in one place.
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('categories', 'name')
                    ->where('user_id', $ownerId)
                    ->where(fn ($query) => $parentId === null ? $query->whereNull('parent_id') : $query->where('parent_id', $parentId))
                    ->ignore($this->category?->id),
            ],
            'kind' => ['required', Rule::enum(CategoryKind::class)],
            // Only top-level categories of the same user can be parents; the model re-checks on save.
            'parentId' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', $ownerId)->whereNull('parent_id'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'name.required' => 'Dê um nome para a categoria.',
            'name.max' => 'Use no máximo 60 caracteres.',
            'name.unique' => 'Já existe uma categoria com este nome aqui.',
            'kind.*' => 'Escolha se é receita ou despesa.',
            'parentId.exists' => 'Escolha uma categoria principal válida.',
        ];
    }
}
