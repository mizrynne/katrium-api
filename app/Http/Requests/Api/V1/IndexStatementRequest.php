<?php

namespace App\Http\Requests\Api\V1;

use App\Support\AuditMonth;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['view:financials', 'manage:financials']) ?? false;
    }

    public function rules(): array
    {
        return [
            'audit_month' => ['sometimes', AuditMonth::rule()],
            'status' => ['sometimes', Rule::in(['draft', 'approved', 'sent'])],
            'unit_id' => ['sometimes', 'integer', 'min:1'],
            'property_id' => ['sometimes', 'integer', 'min:1'],
            'partner_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}