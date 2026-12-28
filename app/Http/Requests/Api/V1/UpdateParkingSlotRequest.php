<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ParkingSlot;
use App\Models\Unit;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateParkingSlotRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:units') && ! PartnerScope::applies($user);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => Str::upper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        /** @var ParkingSlot $slot */
        $slot = $this->route('parkingSlot');

        return [
            'property_id' => ['prohibited'],
            'unit_id' => ['sometimes', 'nullable', 'integer', 'exists:units,id'],
            'code' => ['sometimes', 'required', 'string', 'max:40', Rule::unique('parking_slots', 'code')->ignore($slot->getKey())],
            'label' => ['sometimes', 'required', 'string', 'max:100'],
            'level' => ['sometimes', 'nullable', 'string', 'max:40'],
            'slot_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'default_daily_rate' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'default_monthly_rate' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'monthly_dues' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'partner_share_percent' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'between:0,100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('unit_id') || ! $this->filled('unit_id')) {
                return;
            }

            /** @var ParkingSlot $slot */
            $slot = $this->route('parkingSlot');
            $unit = Unit::query()->find($this->input('unit_id'));

            if ($unit !== null && (int) $unit->property_id !== (int) $slot->property_id) {
                $validator->errors()->add('unit_id', 'The selected unit does not belong to this slot\'s property.');
            }
        }];
    }
}