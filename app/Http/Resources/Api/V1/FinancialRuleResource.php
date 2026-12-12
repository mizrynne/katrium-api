<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\FinancialRule */
class FinancialRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'category' => new TransactionCategoryResource($this->whenLoaded('category')),
            'scope' => $this->scope,
            'property_id' => $this->property_id,
            'property' => $this->whenLoaded('property', fn () => $this->property
                ? ['id' => $this->property->id, 'code' => $this->property->code, 'name' => $this->property->name]
                : null),
            'unit_id' => $this->unit_id,
            'unit' => $this->whenLoaded('unit', fn () => $this->unit
                ? ['id' => $this->unit->id, 'code' => $this->unit->code, 'name' => $this->unit->name]
                : null),
            'rule_type' => $this->rule_type,
            'amount' => $this->amount !== null ? (float) $this->amount : null,
            'percent' => $this->percent !== null ? (float) $this->percent : null,
            'monthly_cap' => $this->monthly_cap !== null ? (float) $this->monthly_cap : null,
            'label' => $this->label,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}