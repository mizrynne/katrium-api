<?php

namespace App\Http\Requests\Api\V1;

use App\Support\AuditMonth;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;

class SendStatementsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('approve:financials') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            'audit_month' => ['required', AuditMonth::rule()],
            'partner_id' => ['sometimes', 'integer', 'exists:users,id'],
        ];
    }
}