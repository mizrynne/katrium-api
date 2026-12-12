<?php

namespace App\Services;

use App\Models\FinancialRule;
use App\Models\Unit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class FinancialRuleService
{
    private const WITH = ['category', 'property:id,code,name', 'unit:id,code,name'];

    public function __construct(private readonly FinancialRuleResolver $resolver) {}

    public function paginate(array $filters): LengthAwarePaginator
    {
        return FinancialRule::query()
            ->with(self::WITH)
            ->when(isset($filters['scope']), fn ($q) => $q->where('scope', $filters['scope']))
            ->when(isset($filters['category_id']), fn ($q) => $q->where('category_id', $filters['category_id']))
            ->when(isset($filters['property_id']), fn ($q) => $q->where('property_id', $filters['property_id']))
            ->when(isset($filters['unit_id']), fn ($q) => $q->where('unit_id', $filters['unit_id']))
            ->when(isset($filters['is_active']), fn ($q) => $q->where('is_active', $filters['is_active']))
            ->orderBy('scope')
            ->orderBy('category_id')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 50)
            ->withQueryString();
    }

    public function create(array $data): FinancialRule
    {
        try {
            $rule = FinancialRule::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'category_id' => ['A rule for this category already exists at this level. Edit it instead.'],
            ]);
        }

        return $rule->refresh()->load(self::WITH);
    }

    public function update(FinancialRule $rule, array $data): FinancialRule
    {
        $rule->update($data);

        return $rule->load(self::WITH);
    }

    public function delete(FinancialRule $rule): void
    {
        // Posted ledger rows are never touched: rule changes only affect future postings.
        $rule->delete();
    }

    public function resolveForUnit(Unit $unit): Collection
    {
        return $this->resolver->forUnit($unit);
    }
}