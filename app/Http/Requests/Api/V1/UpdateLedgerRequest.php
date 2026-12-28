<?php

namespace App\Http\Requests\Api\V1;

use App\Models\LedgerTransaction;
use App\Models\TransactionCategory;
use App\Support\AuditMonth;
use App\Support\Money;
use App\Support\PartnerScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateLedgerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:financials') && ! PartnerScope::applies($user);
    }

    public function rules(): array
    {
        return [
            // Immutable: void the row and create a new one instead.
            'unit_id' => ['prohibited'],
            'category_id' => ['prohibited'],
            'booking_id' => ['prohibited'],
            'property_id' => ['prohibited'],
            'parking_slot_id' => ['prohibited'],
            'adjusts_audit_month' => ['prohibited'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'unit_amount' => ['sometimes', 'numeric', 'decimal:0,2', 'between:-99999999.99,99999999.99'],
            'quantity' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999.99'],
            'transaction_date' => ['sometimes', 'date_format:Y-m-d'],
            'audit_month' => ['sometimes', AuditMonth::rule()],
            'channel' => [
                'sometimes', 'nullable', 'string',
                Rule::in(array_values(array_diff(array_keys(config('statements.channels', [])), ['unassigned']))),
            ],
            'treatment' => ['sometimes', Rule::in(TransactionCategory::TREATMENTS)],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var LedgerTransaction $entry */
            $entry = $this->route('entry');

            if ($this->has('unit_amount') && ! $validator->errors()->has('unit_amount')
                && Money::cents($this->input('unit_amount')) < 0 && $entry->origin !== 'adjustment') {
                $validator->errors()->add('unit_amount', 'Negative amounts are only allowed on adjustments.');
            }

            if ($this->has('description') && blank($this->input('description'))) {
                $category = TransactionCategory::query()->find($entry->category_id);
                if ($category && in_array($category->statement_line, TransactionCategory::ITEMIZED_LINES, true)) {
                    $validator->errors()->add('description', "A description is required for {$category->name}.");
                }
            }

            if ($this->filled('channel') && $entry->booking_id !== null) {
                $validator->errors()->add('channel', 'The channel comes from the booking and cannot be changed.');
            }

            if ($this->filled('audit_month') && $entry->adjusts_audit_month !== null && ! $validator->errors()->has('audit_month')
                && AuditMonth::normalize($this->input('audit_month')) <= $entry->adjusts_audit_month->toDateString()) {
                $validator->errors()->add('audit_month', 'An adjustment must land in a month after the one it adjusts.');
            }

            if ($this->has('treatment') && ! $validator->errors()->has('treatment')
                && $entry->unit_id === null && $this->input('treatment') === 'owner_settlement') {
                $validator->errors()->add('treatment', 'Standalone rows without a unit cannot use owner_settlement treatment.');
            }
        }];
    }
}