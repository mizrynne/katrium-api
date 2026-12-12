<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\LedgerRowRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class BulkStoreLedgerRequest extends FormRequest
{
    use LedgerRowRules;

    public function authorize(): bool
    {
        return $this->authorizeLedgerWrite();
    }

    protected function prepareForValidation(): void
    {
        $defaults = $this->input('defaults');
        $rows = $this->input('rows');

        if (is_array($defaults) && is_array($rows)) {
            $this->merge(['rows' => array_map(fn ($row) => is_array($row) ? $row + $defaults : $row, $rows)]);
        }
    }

    public function rules(): array
    {
        return [
            'defaults' => ['sometimes', 'array'],
            'rows' => ['required', 'array', 'min:1', 'max:100'],
        ] + $this->rowRules('rows.*.');
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('rows', []) as $i => $row) {
                if (is_array($row)) {
                    $this->checkRow($validator, $row, "rows.{$i}.");
                }
            }
        }];
    }
}