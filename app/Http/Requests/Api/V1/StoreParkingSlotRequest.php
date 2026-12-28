<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Unit;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class StoreParkingSlotRequest extends FormRequest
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
        return [
            'property_id' => ['required', 'integer', 'exists:properties,id'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'code' => ['required', 'string', 'max:40', 'unique:parking_slots,code'],
            'label' => ['required', 'string', 'max:100'],
            'level' => ['nullable', 'string', 'max:40'],
            'slot_number' => ['nullable', 'string', 'max:40'],
            'default_daily_rate' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'default_monthly_rate' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'monthly_dues' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'partner_share_percent' => ['nullable', 'numeric', 'decimal:0,2', 'between:0,100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['property_id', 'unit_id']) || ! $this->filled('unit_id')) {
                return;
            }

            $unit = Unit::query()->find($this->input('unit_id'));
            if ($unit !== null && (int) $unit->property_id !== (int) $this->input('property_id')) {
                $validator->errors()->add('unit_id', 'The selected unit does not belong to this property.');
            }
        }];
    }
}