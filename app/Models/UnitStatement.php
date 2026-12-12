<?php

namespace App\Models;

use App\Support\PartnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UnitStatement extends Model
{
    public const LOCKED_STATUSES = ['approved', 'sent'];

    protected $fillable = [
        'unit_id', 'audit_month', 'status', 'partner_id', 'partner_share_percent', 'check_ins', 'nights',
        'gross_income', 'total_expenses', 'net_profit', 'partner_share', 'km_share', 'remittance', 'breakdown',
        'pdf_path', 'approved_by', 'approved_at', 'sent_at', 'send_error',
        'reopened_by', 'reopened_at', 'reopen_reason',
    ];

    protected function casts(): array
    {
        return [
            'audit_month' => 'date',
            'partner_share_percent' => 'decimal:2',
            'gross_income' => 'decimal:2',
            'total_expenses' => 'decimal:2',
            'net_profit' => 'decimal:2',
            'partner_share' => 'decimal:2',
            'km_share' => 'decimal:2',
            'remittance' => 'decimal:2',
            'breakdown' => 'array',
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    /** Partners see only their own approved or sent statements, never drafts. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! PartnerScope::applies($user)) {
            return $query;
        }

        return $query->whereIn('status', self::LOCKED_STATUSES)->where('partner_id', $user->getKey());
    }
}