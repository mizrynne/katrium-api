<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTransactionCategoryRequest;
use App\Http\Requests\Api\V1\UpdateTransactionCategoryRequest;
use App\Http\Resources\Api\V1\TransactionCategoryResource;
use App\Models\TransactionCategory;
use App\Services\TransactionCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class TransactionCategoryController extends Controller
{
    public function __construct(private readonly TransactionCategoryService $categories) {}

    /**
     * List transaction categories
     *
     * Every category (not paginated), ordered by `sort_order`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(TransactionCategory::TYPES)],
            'treatment' => ['nullable', Rule::in(TransactionCategory::TREATMENTS)],
            'is_active' => ['nullable', 'in:true,false,1,0'],
        ]);

        if (isset($filters['is_active'])) {
            $filters['is_active'] = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return TransactionCategoryResource::collection($this->categories->all($filters));
    }

    /**
     * Create a category
     *
     * `slug` is generated from `name` when omitted. `treatment = owner_settlement` rows only affect the owner's remittance, never Net Profit.
     */
    public function store(StoreTransactionCategoryRequest $request): JsonResponse
    {
        return (new TransactionCategoryResource($this->categories->create($request->validated())))
            ->response()->setStatusCode(201);
    }

    /**
     * Update a category
     *
     * `slug` is immutable. `type`/`treatment` are immutable once the category is used; system categories also lock `owner_addback` and `is_active`.
     */
    public function update(UpdateTransactionCategoryRequest $request, TransactionCategory $category): TransactionCategoryResource
    {
        return new TransactionCategoryResource($this->categories->update($category, $request->validated()));
    }

    /**
     * Delete a category
     *
     * Returns `409` for system categories and for categories used by rules or ledger rows (deactivate those instead).
     */
    public function destroy(Request $request, TransactionCategory $category): JsonResponse
    {
        $this->categories->delete($category);

        return response()->json(['message' => 'Category deleted successfully.']);
    }
}