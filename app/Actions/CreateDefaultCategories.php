<?php

namespace App\Actions;

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The starting set of categories every new account gets, so the first imported
 * statement already has somewhere to go. Users rename or delete them freely.
 */
class CreateDefaultCategories
{
    /**
     * @var array<string, array<string, list<string>>>
     */
    public const DEFAULTS = [
        'expense' => [
            'Moradia' => ['Aluguel', 'Condomínio', 'Energia', 'Água', 'Internet'],
            'Alimentação' => ['Mercado', 'Restaurantes', 'Delivery'],
            'Transporte' => ['Combustível', 'Aplicativos', 'Transporte público'],
            'Saúde' => ['Farmácia', 'Plano de saúde', 'Consultas'],
            'Educação' => [],
            'Lazer' => [],
            'Compras' => [],
            'Assinaturas' => [],
            'Impostos e taxas' => [],
            'Outras despesas' => [],
        ],
        'income' => [
            'Salário' => [],
            'Freelance' => [],
            'Rendimentos' => [],
            'Reembolsos' => [],
            'Outras receitas' => [],
        ],
    ];

    public function handle(User $user): void
    {
        // Idempotent: a user who already has categories keeps exactly what they have.
        if ($user->categories()->exists()) {
            return;
        }

        DB::transaction(function () use ($user): void {
            foreach (self::DEFAULTS as $kind => $parents) {
                foreach ($parents as $parentName => $children) {
                    $parent = $user->categories()->create(['name' => $parentName, 'kind' => CategoryKind::from($kind)]);

                    foreach ($children as $childName) {
                        $child = new Category(['name' => $childName, 'kind' => $parent->kind]);
                        $child->user()->associate($user);
                        $child->parent()->associate($parent);
                        $child->save();
                    }
                }
            }
        });
    }
}
