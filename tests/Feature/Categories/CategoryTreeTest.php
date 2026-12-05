<?php

use App\Actions\CreateDefaultCategories;
use App\Enums\CategoryKind;
use App\Exceptions\InvalidCategoryTree;
use App\Models\Category;
use App\Models\User;

it('gives a subcategory the kind of its parent, whatever was asked', function () {
    $parent = Category::factory()->create(['name' => 'Moradia', 'kind' => CategoryKind::Expense]);

    $child = new Category(['name' => 'Aluguel', 'kind' => CategoryKind::Income]);
    $child->user()->associate($parent->user);
    $child->parent()->associate($parent);
    $child->save();

    expect($child->fresh()->kind)->toBe(CategoryKind::Expense);
});

it('keeps the tree to a single level', function () {
    $parent = Category::factory()->create();
    $child = Category::factory()->childOf($parent)->create();

    expect(fn () => Category::factory()->childOf($child)->create())
        ->toThrow(InvalidCategoryTree::class, 'Subcategorias só podem ficar dentro de uma categoria principal.');
});

it('refuses a parent that belongs to another user', function () {
    $foreignParent = Category::factory()->create();

    expect(fn () => Category::factory()->create(['parent_id' => $foreignParent->id]))
        ->toThrow(InvalidCategoryTree::class);
});

it('refuses to turn a category with subcategories into a subcategory', function () {
    $parent = Category::factory()->create();
    Category::factory()->childOf($parent)->create();
    $other = Category::factory()->for($parent->user)->create();

    $parent->parent_id = $other->id;

    expect(fn () => $parent->save())->toThrow(InvalidCategoryTree::class);
});

it('refuses to change the kind of a category with subcategories', function () {
    $parent = Category::factory()->create(['kind' => CategoryKind::Expense]);
    Category::factory()->childOf($parent)->create();

    $parent->kind = CategoryKind::Income;

    expect(fn () => $parent->save())->toThrow(InvalidCategoryTree::class);
});

it('creates the default categories when someone signs up', function () {
    $this->post(route('register.store'), [
        'name' => 'Ana Lima',
        'email' => 'ana@example.com',
        'password' => 'senha-forte-123',
        'password_confirmation' => 'senha-forte-123',
    ])->assertSessionHasNoErrors();

    $user = User::sole();
    $expected = collect(CreateDefaultCategories::DEFAULTS)
        ->flatMap(fn (array $parents) => array_merge(array_keys($parents), ...array_values($parents)))
        ->count();

    expect($user->categories()->count())->toBe($expected)
        ->and($user->categories()->where('kind', 'income')->whereNull('parent_id')->pluck('name')->all())->toContain('Salário')
        ->and($user->categories()->where('name', 'Aluguel')->first()->parent()->value('name'))->toBe('Moradia');
});

it('does not duplicate the default categories when run again', function () {
    $user = User::factory()->create();
    $action = app(CreateDefaultCategories::class);

    $action->handle($user);
    $count = $user->categories()->count();
    $action->handle($user);

    expect($user->categories()->count())->toBe($count);
});
