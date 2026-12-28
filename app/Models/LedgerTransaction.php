<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\PartnerScope;

class LedgerTransaction extends Model
{
    protected $fillable = [
        'unit_id', 'booking_id', 'category_id', 'type', 'treatment', 'origin', 'source_key',
        'description', 'unit_amount', 'quantity', 'amount', 'transaction_date', 'audit_month',
        'adjusts_audit_month', 'is_overridden', 'voided_at', 'void_reason', 'meta', 'channel', 'created_by',
        'property_id', 'parking_slot_id',
    ];

    protected function casts(): array
    {
        return [
            'unit_amount' => 'decimal:2',
            'quantity' => 'decimal:2',
            'amount' => 'decimal:2',
            'transaction_date' => 'date',
            'audit_month' => 'date',
            'adjusts_audit_month' => 'date',
            'is_overridden' => 'boolean',
            'voided_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TransactionCategory::class, 'category_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! PartnerScope::applies($user)) {
            return $query;
        }

        // Partners: own units only, never voided or KM-only rows, and only months whose statement is published.
        return $query
            ->whereNull('voided_at')
            ->where('treatment', '!=', 'management_only')
            ->whereIn('unit_id', Unit::query()->where('partner_id', $user->getKey())->select('id'))
            ->whereExists(fn ($sub) => $sub->selectRaw('1')->from('unit_statements')
                ->whereColumn('unit_statements.unit_id', 'ledger_transactions.unit_id')
                ->whereColumn('unit_statements.audit_month', 'ledger_transactions.audit_month')
                ->whereIn('unit_statements.status', UnitStatement::LOCKED_STATUSES));
    }
}