<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreFinancialRuleRequest;
use App\Http\Requests\Api\V1\UpdateFinancialRuleRequest;
use App\Http\Resources\Api\V1\FinancialRuleResource;
use App\Models\FinancialRule;
use App\Models\Unit;
use App\Services\FinancialRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class FinancialRuleController extends Controller
{
    public function __construct(private readonly FinancialRuleService $rules) {}

    /**
     * List financial rules
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'scope' => ['nullable', Rule::in(FinancialRule::SCOPES)],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'property_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'in:true,false,1,0'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        if (isset($filters['is_active'])) {
            $filters['is_active'] = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return FinancialRuleResource::collection($this->rules->paginate($filters));
    }

    /**
     * Effective rules for a unit
     *
     * The winning rule per category: unit overrides property overrides global. An inactive winner suppresses an inherited rule,
     * so check `is_active` before applying.
     */
    public function resolved(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['unit_id' => ['required', 'integer', 'exists:units,id']]);

        return FinancialRuleResource::collection(
            $this->rules->resolveForUnit(Unit::query()->findOrFail($data['unit_id']))
        );
    }

    /**
     * Create a rule
     *
     * One rule per category per level (`409`-style conflicts return `422` on `category_id`). `flat_per_night` may carry a `monthly_cap`.
     * Posted ledger rows are never rewritten when a rule changes.
     */
    public function store(StoreFinancialRuleRequest $request): JsonResponse
    {
        return (new FinancialRuleResource($this->rules->create($request->validated())))
            ->response()->setStatusCode(201);
    }

    /**
     * Get a rule
     */
    public function show(FinancialRule $rule): FinancialRuleResource
    {
        return new FinancialRuleResource($rule->load(['category', 'property:id,code,name', 'unit:id,code,name']));
    }

    /**
     * Update a rule
     *
     * `category_id`, `scope`, `property_id`, `unit_id` and `rule_type` are immutable: delete and recreate instead.
     */
    public function update(UpdateFinancialRuleRequest $request, FinancialRule $rule): FinancialRuleResource
    {
        return new FinancialRuleResource($this->rules->update($rule, $request->validated()));
    }

    /**
     * Delete a rule
     */
    public function destroy(FinancialRule $rule): JsonResponse
    {
        $this->rules->delete($rule);

        return response()->json(['message' => 'Financial rule deleted successfully.']);
    }
}