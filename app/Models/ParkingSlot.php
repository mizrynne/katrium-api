<?php

namespace App\Models;

use App\Support\PartnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ParkingSlot extends Model
{
    protected $fillable = [
        'property_id',
        'unit_id',
        'code',
        'label',
        'level',
        'slot_number',
        'default_daily_rate',
        'default_monthly_rate',
        'monthly_dues',
        'partner_share_percent',
        'is_active',
    ];

    protected $attributes = [
        'default_daily_rate' => '0.00',
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'unit_id' => 'integer',
            'default_daily_rate' => 'decimal:2',
            'default_monthly_rate' => 'decimal:2',
            'monthly_dues' => 'decimal:2',
            'partner_share_percent' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function rentals(): HasMany
    {
        return $this->hasMany(ParkingRental::class);
    }

    public function ledgerTransactions(): HasMany
    {
        return $this->hasMany(LedgerTransaction::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('is_active'), true);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! PartnerScope::applies($user)) {
            return $query;
        }

        // Partners only see slots tied to units they own; standalone KM slots stay hidden.
        return $query->whereIn(
            $query->getModel()->qualifyColumn('unit_id'),
            Unit::query()->where('partner_id', $user->getKey())->select('id'),
        );
    }
}