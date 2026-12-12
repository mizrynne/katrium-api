<?php

namespace App\Http\Requests\Api\V1;

use App\Support\AuditMonth;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;

class GenerateStatementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:financials') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            'audit_month' => ['required', AuditMonth::rule()],
            'unit_id' => ['sometimes', 'integer', 'exists:units,id'],
            'include_monthly_rows' => ['sometimes', 'boolean'],
        ];
    }
}