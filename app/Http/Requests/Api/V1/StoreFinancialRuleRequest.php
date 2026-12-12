<?php

namespace App\Http\Requests\Api\V1;

use App\Models\FinancialRule;
use App\Models\TransactionCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreFinancialRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage:financials') ?? false;
    }

    public function rules(): array
    {
        $isPercent = $this->input('rule_type') === 'percent_of_revenue';

        return [
            'category_id' => ['required', 'integer', Rule::exists('transaction_categories', 'id')],
            'scope' => ['required', Rule::in(FinancialRule::SCOPES)],
            'property_id' => ['nullable', 'required_if:scope,property', 'prohibited_unless:scope,property', 'integer', 'exists:properties,id'],
            'unit_id' => ['nullable', 'required_if:scope,unit', 'prohibited_unless:scope,unit', 'integer', 'exists:units,id'],
            'rule_type' => ['required', Rule::in(FinancialRule::TYPES)],
            'amount' => [$isPercent ? 'prohibited' : 'required', 'numeric', 'min:0', 'max:9999999999.99'],
            'percent' => [$isPercent ? 'required' : 'prohibited', 'numeric', 'min:0', 'max:100'],
            'monthly_cap' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'prohibited_unless:rule_type,flat_per_night'],
            'label' => ['nullable', 'string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['category_id', 'rule_type'])) {
                return;
            }

            $category = TransactionCategory::query()->find($this->input('category_id'));
            $type = $this->input('rule_type');

            if ($category->treatment === 'owner_settlement' && $type !== 'flat_monthly') {
                $validator->errors()->add('rule_type', 'Owner-settlement categories only support flat_monthly rules.');
            }

            if ($type === 'percent_of_revenue' && $category->type !== 'expense') {
                $validator->errors()->add('rule_type', 'percent_of_revenue applies to expense categories only.');
            }
        }];
    }
}