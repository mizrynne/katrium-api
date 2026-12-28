<?php

namespace App\Http\Requests\Api\V1;

use App\Models\TransactionCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTransactionCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage:financials') ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('transaction_categories', 'slug')],
            'type' => ['required', Rule::in(TransactionCategory::TYPES)],
            'treatment' => ['sometimes', Rule::in(TransactionCategory::TREATMENTS)],
            'statement_line' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/'],
            'owner_addback' => ['sometimes', 'boolean'],
            'requires_monthly_entry' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $treatment = $this->input('treatment', 'operating');

            if ($this->boolean('owner_addback')
                && ($this->input('type') !== 'expense' || $treatment !== 'operating')) {
                $validator->errors()->add('owner_addback', 'owner_addback applies to operating expense categories only.');
            }

            if ($this->boolean('requires_monthly_entry') && $treatment === 'management_only') {
                $validator->errors()->add('requires_monthly_entry', 'requires_monthly_entry cannot be enabled for management_only categories.');
            }
        }];
    }
}