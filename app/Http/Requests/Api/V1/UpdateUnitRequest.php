<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;
use App\Models\Unit;
use App\Http\Requests\Api\V1\Concerns\UnitPricingRules;
use App\Rules\IsBusinessPartner;

class UpdateUnitRequest extends FormRequest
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
        foreach (['owner_code'] as $field) {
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
        /** @var Unit|null $unit */
        $unit = $this->route('unit');
 
        return [
            'property_id' => ['prohibited'],
            'name'        => ['sometimes', 'required', 'string', 'max:255'],
            'parent_id'   => array_values(array_filter([
                'sometimes', 'nullable', 'integer',
                $unit ? Rule::notIn([$unit->getKey()]) : null,
                $unit ? Rule::exists('units', 'id')->where('property_id', $unit->property_id) : null,
            ])),
            'beds24_room_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'qty'            => ['sometimes', 'integer', 'min:1'],
            'capacity'       => ['sometimes', 'integer', 'min:1'],
            'max_adults'     => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_children'   => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_active'      => ['sometimes', 'boolean'],
            'partner_id'     => ['sometimes', 'nullable', 'integer', new IsBusinessPartner()],
            'code'        => ['prohibited'],
            'unit_number' => ['prohibited'],
            'owner_code'  => ['sometimes', 'string', 'regex:/^[A-Z0-9]{2,6}$/'],
            'base_rate'   => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999.99'],
            'partner_share_percent' => ['sometimes', 'numeric', 'between:0,100'],
        ] + $this->pricingRules();
    }

    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->checkPricing($validator, $this->route('unit')),
            function (Validator $validator): void {
                $parentId = $this->input('parent_id');
 
                if (! $parentId || $validator->errors()->has('parent_id')) {
                    return;
                }
 
                /** @var Unit $unit */
                $unit   = $this->route('unit');
                $parent = Unit::query()->find($parentId);
 
                if ($parent && $parent->hasAncestor($unit->getKey())) {
                    $validator->errors()->add('parent_id', 'A unit cannot be assigned a parent that is its own descendant.');
                }
            },
        ];
    }
}
