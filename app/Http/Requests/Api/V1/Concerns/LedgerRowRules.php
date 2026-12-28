<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Booking;
use App\Models\TransactionCategory;
use App\Support\AuditMonth;
use App\Support\Money;
use App\Support\PartnerScope;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait LedgerRowRules
{
    protected function authorizeLedgerWrite(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('manage:financials') && ! PartnerScope::applies($user);
    }

    protected function rowRules(string $p = ''): array
    {
        return [
            "{$p}unit_id" => ['required', 'integer', 'exists:units,id'],
            "{$p}category_id" => ['required', 'integer', Rule::exists('transaction_categories', 'id')->where('is_active', true)],
            "{$p}booking_id" => ['nullable', 'integer', 'exists:bookings,id'],
            "{$p}description" => ['nullable', 'string', 'max:255'],
            "{$p}unit_amount" => ['required', 'numeric', 'decimal:0,2', 'between:-99999999.99,99999999.99'],
            "{$p}quantity" => ['sometimes', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999.99'],
            "{$p}transaction_date" => ['required', 'date_format:Y-m-d'],
            "{$p}audit_month" => ['nullable', AuditMonth::rule()],
            "{$p}adjusts_audit_month" => ['nullable', AuditMonth::rule()],
            "{$p}channel" => ['nullable', 'string', Rule::in(config('beds24.manual_ota_sources'))],
            "{$p}treatment" => ['sometimes', 'nullable', Rule::in(TransactionCategory::TREATMENTS)],
        ];
    }

    protected function checkRow(Validator $validator, array $row, string $p = ''): void
    {
        $fields = ['unit_id', 'category_id', 'booking_id', 'unit_amount', 'audit_month', 'adjusts_audit_month'];
        if ($validator->errors()->hasAny(array_map(fn ($f) => $p.$f, $fields))) {
            return;
        }

        $category = TransactionCategory::query()->find($row['category_id'] ?? null);
        if (! $category) {
            return;
        }

        $isAdjustment = filled($row['adjusts_audit_month'] ?? null);

        if (! $isAdjustment && Money::cents($row['unit_amount'] ?? 0) < 0) {
            $validator->errors()->add("{$p}unit_amount", 'Negative amounts are only allowed on adjustments.');
        }

        if (in_array($category->statement_line, TransactionCategory::ITEMIZED_LINES, true) && blank($row['description'] ?? null)) {
            $validator->errors()->add("{$p}description", "A description is required for {$category->name}.");
        }

        if (filled($row['booking_id'] ?? null)) {
            $booking = Booking::query()->find($row['booking_id']);

            if (! $booking || $booking->unit_id !== (int) $row['unit_id']) {
                $validator->errors()->add("{$p}booking_id", 'This booking does not belong to the selected unit.');
            }

            if (filled($row['channel'] ?? null)) {
                $validator->errors()->add("{$p}channel", 'The channel comes from the booking; remove it.');
            }
        }

        if ($isAdjustment) {
            $landing = AuditMonth::normalize($row['audit_month'] ?? AuditMonth::current());

            if ($landing <= AuditMonth::normalize($row['adjusts_audit_month'])) {
                $validator->errors()->add("{$p}audit_month", 'An adjustment must land in a month after the one it adjusts.');
            }
        }
    }
}