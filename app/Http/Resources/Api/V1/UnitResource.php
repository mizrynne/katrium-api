<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Support\PartnerScope;

/** @mixin \App\Models\Unit */
class UnitResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $internal = ! PartnerScope::applies($request->user());
 
        return [
            'id'             => $this->id,
            'property_id'    => $this->property_id,
            'parent_id'      => $this->parent_id,
            'name'           => $this->name,
            'unit_number'    => $this->unit_number,
            'code'           => $this->code,
            'owner_code'     => $this->owner_code,
            'display_code'   => $this->display_code,
            'base_rate'      => $this->when($internal, $this->base_rate !== null ? (float) $this->base_rate : null),
            'effective_rate' => $this->when($internal, fn () => ($rate = $this->base_rate ?? $this->property?->base_rate) !== null ? (float) $rate : null),
            'beds24_room_id' => $this->when($internal, $this->beds24_room_id),
            'base_pax'       => $this->when($internal, $this->base_pax),
            'extra_pax_rate' => $this->when($internal, $this->extra_pax_rate !== null ? (float) $this->extra_pax_rate : null),
            'infant_capacity' => $this->infant_capacity,
            'allows_pets'    => $this->allows_pets,
            'pet_capacity'   => $this->pet_capacity,
            'pet_rate'       => $this->when($internal, $this->pet_rate !== null ? (float) $this->pet_rate : null),
            'pet_fee_type'   => $this->when($internal, $this->pet_fee_type),
            'direct_booking_ready' => $this->when($internal, fn () => $this->missingDirectBookingConfig() === []),
            'missing_config' => $this->when($internal, fn () => $this->missingDirectBookingConfig()),
            'qty'            => $this->qty,
            'capacity'       => $this->capacity,
            'max_adults'     => $this->max_adults,
            'max_children'   => $this->max_children,
            'is_active'      => $this->is_active,
            'partner_id'     => $this->partner_id,
            'partner_share_percent' => $this->when($internal, $this->partner_share_percent !== null ? (float) $this->partner_share_percent : null),
            'partner'        => $this->whenLoaded('partner', fn () => [
                'id'    => $this->partner->id,
                'name'  => $this->partner->name,
                'email' => $this->partner->email,
            ]),
            'property'       => new PropertyResource($this->whenLoaded('property')),
            'parent'         => new UnitResource($this->whenLoaded('parent')),
            'children'       => UnitResource::collection($this->whenLoaded('children')),
            'created_at'     => $this->created_at?->toIso8601String(),
            'updated_at'     => $this->updated_at?->toIso8601String(),
        ];
    }
}
