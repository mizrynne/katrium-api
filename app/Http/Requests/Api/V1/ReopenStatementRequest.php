<?php

namespace App\Http\Requests\Api\V1;

use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;

class ReopenStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('approve:financials') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:255']];
    }
}