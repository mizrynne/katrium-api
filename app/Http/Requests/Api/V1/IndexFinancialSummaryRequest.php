<?php

namespace App\Http\Requests\Api\V1;

use App\Support\AuditMonth;
use Illuminate\Foundation\Http\FormRequest;

class IndexFinancialSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['view:financials', 'manage:financials']) ?? false;
    }

    public function rules(): array
    {
        return [
            'audit_month' => ['required', AuditMonth::rule()],
            'unit_id' => ['sometimes', 'integer', 'min:1'],
            'property_id' => ['sometimes', 'integer', 'min:1'],
            'partner_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}