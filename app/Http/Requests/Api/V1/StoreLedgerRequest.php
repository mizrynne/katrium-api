<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\LedgerRowRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreLedgerRequest extends FormRequest
{
    use LedgerRowRules;

    public function authorize(): bool
    {
        return $this->authorizeLedgerWrite();
    }

    public function rules(): array
    {
        return $this->rowRules();
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkRow($validator, $this->all())];
    }
}