<?php

namespace App\Models;

use App\Enums\CategoryKind;
use App\Exceptions\InvalidCategoryTree;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An income or expense category, optionally under a parent ("Moradia › Aluguel").
 * The tree has a single level and a subcategory always has its parent's kind: these
 * rules are enforced here, on every save, not only by the screen that edits them.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $parent_id
 * @property string $name
 * @property CategoryKind $kind
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read Category|null $parent
 */
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    protected $fillable = ['name', 'kind'];

    protected static function booted(): void
    {
        static::saving(function (Category $category): void {
            $category->guardTree();
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function isTopLevel(): bool
    {
        return $this->parent_id === null;
    }

    public function fullName(): string
    {
        return $this->parent_id === null ? $this->name : "{$this->parent?->name} › {$this->name}";
    }

    private function guardTree(): void
    {
        if ($this->parent_id === null) {
            if ($this->exists && $this->isDirty('kind') && $this->children()->exists()) {
                throw InvalidCategoryTree::kindChangeWithChildren();
            }

            return;
        }

        if ($this->exists && $this->parent_id === $this->id) {
            throw InvalidCategoryTree::ownParent();
        }

        $parent = Category::query()->find($this->parent_id);

        if ($parent === null || $parent->user_id !== $this->user_id) {
            throw InvalidCategoryTree::foreignParent();
        }

        if ($parent->parent_id !== null) {
            throw InvalidCategoryTree::tooDeep();
        }

        if ($this->exists && $this->children()->exists()) {
            throw InvalidCategoryTree::parentWithChildren();
        }

        // A subcategory always follows its parent: "Moradia › Aluguel" cannot be income.
        $this->kind = $parent->kind;
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'kind' => CategoryKind::class,
        ];
    }
}
