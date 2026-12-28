<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Unit;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Direct-booking rate, occupancy and pet fields shared by the unit store and update requests. */
trait UnitPricingRules
{
    /** @return array<string, array<mixed>> */
    protected function pricingRules(): array
    {
        return [
            /** Guests included in base_rate. Set together with extra_pax_rate; both empty = pricing not configured. */
            'base_pax' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:99', 'required_with:extra_pax_rate'],
            /** Per night, per adult or child over base_pax. 0 = no surcharge. */
            'extra_pax_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99', 'required_with:base_pax'],
            /** Infants under 2: free, outside base_pax. */
            'infant_capacity' => ['sometimes', 'integer', 'min:0', 'max:99'],
            'allows_pets' => ['sometimes', 'boolean'],
            'pet_capacity' => ['sometimes', 'integer', 'min:0', 'max:99'],
            'pet_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'pet_fee_type' => ['sometimes', 'nullable', Rule::in(Unit::PET_FEE_TYPES)],
        ];
    }

    /** Mirrors the table CHECK constraints so clients get a 422 instead of a database error. */
    protected function checkPricing(Validator $validator, ?Unit $current): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $value = fn (string $key) => $this->has($key) ? $this->input($key) : $current?->getAttribute($key);

        if (($value('base_pax') === null) !== ($value('extra_pax_rate') === null)) {
            $validator->errors()->add('base_pax', 'base_pax and extra_pax_rate are set together or cleared together.');
        }

        if (filter_var($value('allows_pets') ?? false, FILTER_VALIDATE_BOOLEAN)) {
            if ((int) $value('pet_capacity') < 1) {
                $validator->errors()->add('pet_capacity', 'pet_capacity must be at least 1 when pets are allowed.');
            }
            foreach (['pet_rate', 'pet_fee_type'] as $field) {
                if ($value($field) === null) {
                    $validator->errors()->add($field, "{$field} is required when pets are allowed.");
                }
            }
        }
    }
}
