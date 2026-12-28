<?php

namespace App\Http\Requests\Api\V1;

use App\Support\AuditMonth;
use App\Models\TransactionCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexLedgerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['view:financials', 'manage:financials']) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('include_voided')) {
            $this->merge(['include_voided' => filter_var($this->input('include_voided'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)]);
        }
    }

    public function rules(): array
    {
        return [
            'unit_id' => ['sometimes', 'integer', 'min:1'],
            'property_id' => ['sometimes', 'integer', 'min:1'],
            'audit_month' => ['sometimes', AuditMonth::rule()],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'booking_id' => ['sometimes', 'integer', 'min:1'],
            'parking_slot_id' => ['sometimes', 'integer', 'min:1'],
            'type' => ['sometimes', Rule::in(TransactionCategory::TYPES)],
            'treatment' => ['sometimes', Rule::in(TransactionCategory::TREATMENTS)],
            'origin' => ['sometimes', Rule::in(['manual', 'booking', 'rule', 'adjustment'])],
            'channel' => ['sometimes', 'string', 'max:30'],
            'include_voided' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', Rule::in(['transaction_date', '-transaction_date', 'created_at', '-created_at', 'amount', '-amount'])],
            'per_page' => ['sometimes', 'integer', 'between:1,200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}