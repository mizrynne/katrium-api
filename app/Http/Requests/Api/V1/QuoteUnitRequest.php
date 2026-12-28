<?php

namespace App\Http\Requests\Api\V1;

use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;

class QuoteUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:bookings') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            /** A date (YYYY-MM-DD, property check-in time applied) or a wall-clock datetime in the property's timezone. */
            'check_in' => ['required', 'date'],
            'check_out' => ['required', 'date', 'after:check_in'],
            /** Defaults to 1. */
            'adults' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'children' => ['sometimes', 'integer', 'min:0', 'max:99'],
            'infants' => ['sometimes', 'integer', 'min:0', 'max:99'],
            'pets' => ['sometimes', 'integer', 'min:0', 'max:99'],
        ];
    }
}
