<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ParkingSlot */
class ParkingSlotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'property_id' => $this->property_id,
            'property' => $this->whenLoaded('property', fn () => $this->property ? [
                'id' => $this->property->id,
                'code' => $this->property->code,
                'name' => $this->property->name,
            ] : null),
            'unit_id' => $this->unit_id,
            'unit' => $this->whenLoaded('unit', fn () => $this->unit ? [
                'id' => $this->unit->id,
                'code' => $this->unit->code,
                'display_code' => $this->unit->display_code,
                'name' => $this->unit->name,
            ] : null),
            'is_standalone' => $this->unit_id === null,
            'code' => $this->code,
            'label' => $this->label,
            'level' => $this->level,
            'slot_number' => $this->slot_number,
            'default_daily_rate' => (float) $this->default_daily_rate,
            'default_monthly_rate' => $this->default_monthly_rate !== null ? (float) $this->default_monthly_rate : null,
            'monthly_dues' => $this->monthly_dues !== null ? (float) $this->monthly_dues : null,
            'partner_share_percent' => $this->partner_share_percent !== null ? (float) $this->partner_share_percent : null,
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}