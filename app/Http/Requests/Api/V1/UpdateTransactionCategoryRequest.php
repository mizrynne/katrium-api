<?php

namespace App\Http\Requests\Api\V1;

use App\Models\TransactionCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTransactionCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage:financials') ?? false;
    }

    public function rules(): array
    {
        return [
            'slug' => ['prohibited'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'type' => ['sometimes', Rule::in(TransactionCategory::TYPES)],
            'treatment' => ['sometimes', Rule::in(TransactionCategory::TREATMENTS)],
            'statement_line' => ['sometimes', 'required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/'],
            'owner_addback' => ['sometimes', 'boolean'],
            'requires_monthly_entry' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var TransactionCategory $category */
            $category = $this->route('category');
            $addback = $this->has('owner_addback') ? $this->boolean('owner_addback') : $category->owner_addback;
            $requiresMonthlyEntry = $this->has('requires_monthly_entry')
                ? $this->boolean('requires_monthly_entry')
                : $category->requires_monthly_entry;
            $type = $this->input('type', $category->type);
            $treatment = $this->input('treatment', $category->treatment);

            if ($addback && ($type !== 'expense' || $treatment !== 'operating')) {
                $validator->errors()->add('owner_addback', 'owner_addback applies to operating expense categories only.');
            }

            if ($requiresMonthlyEntry && $treatment === 'management_only') {
                $validator->errors()->add('requires_monthly_entry', 'requires_monthly_entry cannot be enabled for management_only categories.');
            }
        }];
    }
}