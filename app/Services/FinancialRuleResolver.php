<?php

namespace App\Services;

use App\Models\FinancialRule;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class FinancialRuleResolver
{
    private const PRECEDENCE = ['unit' => 3, 'property' => 2, 'global' => 1];

    /** The winning rule per category (most specific level), active or not. An inactive winner suppresses inherited rules. */
    public function forUnit(Unit $unit): Collection
    {
        return FinancialRule::query()
            ->with(['category', 'property:id,code,name', 'unit:id,code,name'])
            ->where(fn (Builder $q) => $q
                ->where('scope', 'global')
                ->orWhere(fn (Builder $p) => $p->where('scope', 'property')->where('property_id', $unit->property_id))
                ->orWhere(fn (Builder $u) => $u->where('scope', 'unit')->where('unit_id', $unit->getKey())))
            ->get()
            ->groupBy('category_id')
            ->map(fn (Collection $rules) => $rules->sortByDesc(fn (FinancialRule $r) => self::PRECEDENCE[$r->scope])->first())
            ->sortBy(fn (FinancialRule $r) => $r->category->sort_order)
            ->values();
    }

    /** Rules that actually apply: the winner is active and its category is active. */
    public function activeForUnit(Unit $unit): Collection
    {
        return $this->forUnit($unit)
            ->filter(fn (FinancialRule $r) => $r->is_active && $r->category->is_active)
            ->values();
    }
}