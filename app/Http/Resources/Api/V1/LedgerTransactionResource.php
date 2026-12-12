<?php

namespace App\Http\Resources\Api\V1;

use App\Support\PartnerScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\LedgerTransaction */
class LedgerTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $internal = ! PartnerScope::applies($request->user());

        return [
            'id' => $this->id,
            'unit_id' => $this->unit_id,
            'unit' => $this->whenLoaded('unit', fn () => [
                'id' => $this->unit->id,
                'code' => $this->unit->code,
                'display_code' => $this->unit->display_code,
                'name' => $this->unit->name,
            ]),
            'booking_id' => $this->booking_id,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'slug' => $this->category->slug,
                'name' => $this->category->name,
                'statement_line' => $this->category->statement_line,
                'type' => $this->category->type,
                'treatment' => $this->category->treatment,
            ]),
            'type' => $this->type,
            'treatment' => $this->treatment,
            'origin' => $this->origin,
            'description' => $this->description,
            'unit_amount' => (float) $this->unit_amount,
            'quantity' => (float) $this->quantity,
            'amount' => (float) $this->amount,
            'transaction_date' => $this->transaction_date?->toDateString(),
            'audit_month' => $this->audit_month?->toDateString(),
            'adjusts_audit_month' => $this->adjusts_audit_month?->toDateString(),
            'channel' => $this->channel,
            'is_overridden' => $this->is_overridden,
            'is_voided' => $this->voided_at !== null,
            'voided_at' => $this->when($internal, $this->voided_at?->toIso8601String()),
            'void_reason' => $this->when($internal, $this->void_reason),
            'meta' => $this->when($internal, $this->meta),
            'created_by' => $this->when($internal, $this->created_by),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}