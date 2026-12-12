<?php

namespace App\Http\Resources\Api\V1;

use App\Support\AuditMonth;
use App\Support\PartnerScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\UnitStatement */
class UnitStatementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $internal = ! PartnerScope::applies($request->user());
        $draft = $this->status === 'draft';
        $live = $draft ? $this->getAttribute('live') : null;
        $f = fn ($v) => $v === null ? null : (float) $v;
        $monthEnded = $this->audit_month->toDateString() < AuditMonth::current();
        $missing = $live['missing_required_categories'] ?? [];
        $partner = $draft ? $this->unit?->partner : $this->partner;

        $numbers = $draft
            ? [
                'partner_share_percent' => $live['partner_share_percent'] ?? null,
                'check_ins' => $live['check_ins'] ?? null,
                'nights' => $live['nights'] ?? null,
                'gross_income' => $live['income']['total'] ?? null,
                'total_expenses' => $live['expenses']['total'] ?? null,
                'net_profit' => $live['net_profit'] ?? null,
                'partner_share' => $live['partner_share'] ?? null,
                'km_share' => $live['km_share'] ?? null,
                'remittance' => $live['remittance'] ?? null,
            ]
            : [
                'partner_share_percent' => $f($this->partner_share_percent),
                'check_ins' => $this->check_ins,
                'nights' => $this->nights,
                'gross_income' => $f($this->gross_income),
                'total_expenses' => $f($this->total_expenses),
                'net_profit' => $f($this->net_profit),
                'partner_share' => $f($this->partner_share),
                'km_share' => $f($this->km_share),
                'remittance' => $f($this->remittance),
            ];

        return [
            'id' => $this->id,
            'unit_id' => $this->unit_id,
            'unit' => $this->whenLoaded('unit', fn () => [
                'id' => $this->unit->id,
                'code' => $this->unit->code,
                'display_code' => $this->unit->display_code,
                'name' => $this->unit->name,
                'property_id' => $this->unit->property_id,
            ]),
            'audit_month' => $this->audit_month->toDateString(),
            'status' => $this->status,
            'is_live' => $draft,
            'partner' => $partner ? ['id' => $partner->id, 'name' => $partner->name] : null,
        ] + $numbers + [
            'month_ended' => $monthEnded,
            'missing_required_categories' => $this->when($internal && $draft, $missing),
            'can_approve' => $this->when($internal, $draft && $monthEnded && $live !== null && $missing === []),
            'approved_by' => $this->when($internal, $this->approved_by),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'send_error' => $this->when($internal, $this->send_error),
            'pdf_available' => $this->pdf_path !== null,
            'reopened_at' => $this->when($internal, $this->reopened_at?->toIso8601String()),
            'reopen_reason' => $this->when($internal, $this->reopen_reason),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}