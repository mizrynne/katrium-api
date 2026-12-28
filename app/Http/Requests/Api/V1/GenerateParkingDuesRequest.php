<?php

namespace App\Http\Requests\Api\V1;

use App\Support\AuditMonth;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;

class GenerateParkingDuesRequest extends FormRequest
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
            'parking_slot_id' => ['nullable', 'integer', 'exists:parking_slots,id'],
        ];
    }
}