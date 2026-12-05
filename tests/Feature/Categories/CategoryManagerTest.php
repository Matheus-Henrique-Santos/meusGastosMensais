<?php

use App\Enums\CategoryKind;
use App\Livewire\Categories\CategoryManager;
use App\Models\Category;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->housing = Category::factory()->for($this->user)->create(['name' => 'Moradia', 'kind' => CategoryKind::Expense]);
    $this->salary = Category::factory()->for($this->user)->income()->create(['name' => 'Salário']);
});

it('sends guests to the login page', function () {
    $this->get(route('categories.index'))->assertRedirect(route('login'));
});

it('shows expenses and income with their subcategories, only for the signed in user', function () {
    Category::factory()->childOf($this->housing)->create(['name' => 'Aluguel']);
    Category::factory()->create(['name' => 'Categoria alheia']);

    $this->actingAs($this->user)->get(route('categories.index'))
        ->assertOk()
        ->assertSeeInOrder(['Despesas', 'Moradia', 'Aluguel', 'Receitas', 'Salário'])
        ->assertDontSee('Categoria alheia');
});

it('creates a top-level category', function () {
    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('create', 'income')
        ->assertSet('form.kind', 'income')
        ->set('form.name', 'Freelance')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false);

    $category = $this->user->categories()->where('name', 'Freelance')->sole();

    expect($category->kind)->toBe(CategoryKind::Income)->and($category->parent_id)->toBeNull();
});

it('creates a subcategory that follows the kind of its parent', function () {
    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('create', 'expense', $this->housing->id)
        ->assertSet('form.parentId', (string) $this->housing->id)
        ->set('form.kind', 'income')
        ->set('form.name', 'Condomínio')
        ->call('save')
        ->assertHasNoErrors();

    $child = Category::query()->where('name', 'Condomínio')->sole();

    expect($child->parent_id)->toBe($this->housing->id)->and($child->kind)->toBe(CategoryKind::Expense);
});

it('switches the kind on screen when a parent is picked', function () {
    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('create', 'expense')
        ->set('form.parentId', (string) $this->salary->id)
        ->assertSet('form.kind', 'income');
});

it('allows the same name under different parents but not twice in the same place', function () {
    Category::factory()->childOf($this->housing)->create(['name' => 'Outros']);

    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('create', 'income', $this->salary->id)
        ->set('form.name', 'Outros')
        ->call('save')
        ->assertHasNoErrors()
        ->call('create', 'expense', $this->housing->id)
        ->set('form.name', 'Outros')
        ->call('save')
        ->assertHasErrors(['form.name' => 'unique'])
        ->call('create', 'expense')
        ->set('form.name', 'Moradia')
        ->call('save')
        ->assertHasErrors(['form.name' => 'unique']);
});

it('rejects a subcategory or a foreign category as parent', function () {
    $child = Category::factory()->childOf($this->housing)->create();
    $foreign = Category::factory()->create();

    foreach ([$child, $foreign] as $parent) {
        Livewire::actingAs($this->user)->test(CategoryManager::class)
            ->call('create', 'expense')
            ->set('form.name', 'Nova')
            ->set('form.parentId', (string) $parent->id)
            ->call('save')
            ->assertHasErrors('form.parentId');
    }

    expect(Category::query()->where('name', 'Nova')->exists())->toBeFalse();
});

it('shows why a category with subcategories cannot move under another one', function () {
    Category::factory()->childOf($this->housing)->create();
    $other = Category::factory()->for($this->user)->create(['name' => 'Casa']);

    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('edit', $this->housing->id)
        ->set('form.parentId', (string) $other->id)
        ->call('save')
        ->assertHasErrors('form.parentId');

    expect($this->housing->fresh()->parent_id)->toBeNull();
});

it('deletes a category but not one that still has subcategories', function () {
    $child = Category::factory()->childOf($this->housing)->create(['name' => 'Aluguel']);

    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call('delete', $this->housing->id)
        ->assertSet('problem', 'Exclua ou mova as subcategorias de "Moradia" antes.')
        ->call('delete', $child->id)
        ->assertSet('notice', 'Categoria "Aluguel" excluída.')
        ->call('delete', $this->housing->id);

    expect($this->user->categories()->pluck('name')->all())->toBe(['Salário']);
});

it('answers 404 for categories of another user, whatever the action', function (string $action, array $arguments) {
    $foreign = Category::factory()->create(['name' => 'Alheia']);

    Livewire::actingAs($this->user)->test(CategoryManager::class)
        ->call($action, ...array_map(fn ($argument) => $argument === 'foreign' ? $foreign->id : $argument, $arguments))
        ->assertNotFound();

    expect($foreign->fresh()->name)->toBe('Alheia');
})->with([
    'edit' => ['edit', ['foreign']],
    'delete' => ['delete', ['foreign']],
    'add a subcategory' => ['create', ['expense', 'foreign']],
]);
