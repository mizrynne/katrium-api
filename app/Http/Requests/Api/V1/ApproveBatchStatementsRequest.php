<?php

namespace App\Http\Requests\Api\V1;

use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;

class ApproveBatchStatementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('approve:financials') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.statement_id' => ['required', 'integer', 'distinct', 'exists:unit_statements,id'],
            'items.*.expected_net_profit' => ['required', 'numeric', 'decimal:0,2'],
            'items.*.expected_partner_share' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2'],
            'items.*.expected_remittance' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2'],
        ];
    }
}