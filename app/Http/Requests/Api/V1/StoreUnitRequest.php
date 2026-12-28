<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;
use App\Http\Requests\Api\V1\Concerns\UnitPricingRules;
use App\Rules\IsBusinessPartner;
use Illuminate\Validation\Validator;

class StoreUnitRequest extends FormRequest
{
    use UnitPricingRules;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('manage:units') ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['unit_number', 'owner_code'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = strtoupper(trim($value));
                $this->merge([$field => $value === '' ? null : $value]);
            }
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'property_id'    => ['required', 'integer', Rule::exists('properties', 'id')->where('is_active', true)],
            'name'           => ['required', 'string', 'max:255'],
            'parent_id'      => ['nullable', 'integer', Rule::exists('units', 'id')->where('property_id', $this->input('property_id'))],
            'beds24_room_id' => ['nullable', 'string', 'max:255'],
            'qty'            => ['sometimes', 'integer', 'min:1'],
            'capacity'       => ['sometimes', 'integer', 'min:1'],
            'max_adults'     => ['nullable', 'integer', 'min:1'],
            'max_children'   => ['nullable', 'integer', 'min:0'],
            'is_active'      => ['sometimes', 'boolean'],
            'partner_id'     => ['nullable', 'integer', new IsBusinessPartner()],
            'unit_number'    => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-]*$/',
                                Rule::unique('units', 'unit_number')->where('property_id', $this->input('property_id'))],
            'owner_code'     => ['nullable', 'string', 'regex:/^[A-Z0-9]{2,6}$/'],
            'base_rate'      => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'partner_share_percent' => ['sometimes', 'numeric', 'between:0,100'],
        ] + $this->pricingRules();
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkPricing($validator, null)];
    }
}
