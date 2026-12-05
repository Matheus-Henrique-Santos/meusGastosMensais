<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CategoryKind;
use App\Http\Resources\V1\CategoryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class CategoryController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate(['kind' => ['nullable', Rule::enum(CategoryKind::class)]]);

        return CategoryResource::collection(
            $this->user($request)->categories()
                ->when($filters['kind'] ?? null, fn ($query, string $kind) => $query->where('kind', $kind))
                ->orderByRaw('coalesce(parent_id, id)')
                ->orderByRaw('parent_id is not null')
                ->orderBy('name')
                ->get(),
        );
    }
}
