<?php

namespace App\Http\Requests\Api\V1\Concerns;

/** Guest counts and the operational pet/vehicle details shared by the booking store and update requests. */
trait BookingDetailRules
{
    /** @return array<string, array<mixed>> */
    protected function detailRules(): array
    {
        $s = ['sometimes'];

        return [
            'num_infants' => [...$s, 'integer', 'min:0', 'max:99'],
            'num_pets' => [...$s, 'integer', 'min:0', 'max:99'],

            // One entry per pet. Operational information only: it never enters price or ledger math.
            'pet_details' => [...$s, 'nullable', 'array', 'max:20'],
            'pet_details.*' => ['array'],
            'pet_details.*.name' => ['required', 'string', 'max:100'],
            'pet_details.*.breed' => ['nullable', 'string', 'max:100'],
            'pet_details.*.age' => ['nullable', 'string', 'max:30'],
            'pet_details.*.owner_name' => ['nullable', 'string', 'max:150'],
            'pet_details.*.last_vaccination_date' => ['nullable', 'date_format:Y-m-d'],

            // One entry per vehicle.
            'vehicle_details' => [...$s, 'nullable', 'array', 'max:20'],
            'vehicle_details.*' => ['array'],
            'vehicle_details.*.model' => ['required', 'string', 'max:100'],
            'vehicle_details.*.color' => ['nullable', 'string', 'max:50'],
            'vehicle_details.*.plate_number' => ['required', 'string', 'max:20'],   
            'vehicle_details.*.has_parking_slot' => ['nullable', 'boolean'],
            'vehicle_details.*.slot_note' => ['nullable', 'string', 'max:100'],

            /** Required when a direct booking's total_price differs from the computed quote. */
            'price_override_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
