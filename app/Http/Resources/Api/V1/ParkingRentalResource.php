<?php

namespace App\Http\Resources\Api\V1;

use App\Support\PartnerScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ParkingRental */
class ParkingRentalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $internal = ! PartnerScope::applies($request->user());
        $starts = $this->starts_at?->toDateString();
        $ends = $this->ends_at?->toDateString();

        return [
            'id' => $this->id,
            'parking_slot_id' => $this->parking_slot_id,
            'parking_slot' => $this->whenLoaded('parkingSlot', fn () => $this->parkingSlot ? [
                'id' => $this->parkingSlot->id,
                'property_id' => $this->parkingSlot->property_id,
                'unit_id' => $this->parkingSlot->unit_id,
                'code' => $this->parkingSlot->code,
                'label' => $this->parkingSlot->label,
                'level' => $this->parkingSlot->level,
                'slot_number' => $this->parkingSlot->slot_number,
                'property' => $this->parkingSlot->relationLoaded('property') && $this->parkingSlot->property ? [
                    'id' => $this->parkingSlot->property->id,
                    'code' => $this->parkingSlot->property->code,
                    'name' => $this->parkingSlot->property->name,
                ] : null,
                'unit' => $this->parkingSlot->relationLoaded('unit') && $this->parkingSlot->unit ? [
                    'id' => $this->parkingSlot->unit->id,
                    'code' => $this->parkingSlot->unit->code,
                    'display_code' => $this->parkingSlot->unit->display_code,
                    'name' => $this->parkingSlot->unit->name,
                ] : null,
            ] : null),
            'booking_id' => $this->booking_id,
            'booking' => $this->whenLoaded('booking', fn () => $this->booking ? [
                'id' => $this->booking->id,
                'unit_id' => $this->booking->unit_id,
                'check_in' => $this->booking->check_in?->format('Y-m-d\TH:i:s'),
                'check_out' => $this->booking->check_out?->format('Y-m-d\TH:i:s'),
                'status' => $this->booking->status,
            ] : null),
            'renter_name' => $this->renter_name,
            'renter_contact' => $internal ? $this->renter_contact : null,
            'vehicle_details' => $this->vehicle_details,
            'rental_type' => $this->rental_type,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'days' => ($this->starts_at && $this->ends_at)
                ? (int) $this->starts_at->copy()->startOfDay()->diffInDays($this->ends_at->copy()->startOfDay())
                : 0,
            'total_amount' => (float) $this->total_amount,
            'payment_status' => $this->payment_status,
            'payment_method' => $internal ? $this->payment_method : null,
            'reference_no' => $internal ? $this->reference_no : null,
            'status' => $this->status,
            'notes' => $internal ? $this->notes : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}