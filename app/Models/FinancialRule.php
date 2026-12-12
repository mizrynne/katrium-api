<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialRule extends Model
{
    public const SCOPES = ['global', 'property', 'unit'];
    public const TYPES = ['flat_per_booking', 'flat_per_night', 'flat_monthly', 'percent_of_revenue'];

    protected $fillable = [
        'category_id', 'scope', 'property_id', 'unit_id', 'rule_type',
        'amount', 'percent', 'monthly_cap', 'label', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'property_id' => 'integer',
            'unit_id' => 'integer',
            'amount' => 'decimal:2',
            'percent' => 'decimal:2',
            'monthly_cap' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TransactionCategory::class, 'category_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}