<?php

namespace App\Http\Requests\Api\V1;

use App\Models\FinancialRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateFinancialRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage:financials') ?? false;
    }

    public function rules(): array
    {
        return [
            // Immutable: delete and recreate to change them.
            'category_id' => ['prohibited'],
            'scope' => ['prohibited'],
            'property_id' => ['prohibited'],
            'unit_id' => ['prohibited'],
            'rule_type' => ['prohibited'],
            'amount' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'monthly_cap' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var FinancialRule $rule */
            $rule = $this->route('rule');
            $isPercent = $rule->rule_type === 'percent_of_revenue';

            if ($isPercent && $this->filled('amount')) {
                $validator->errors()->add('amount', 'This is a percent rule; set percent instead.');
            }
            if (! $isPercent && $this->filled('percent')) {
                $validator->errors()->add('percent', 'This rule uses a fixed amount; set amount instead.');
            }
            if ($this->filled('monthly_cap') && $rule->rule_type !== 'flat_per_night') {
                $validator->errors()->add('monthly_cap', 'monthly_cap applies to flat_per_night rules only.');
            }
        }];
    }
}