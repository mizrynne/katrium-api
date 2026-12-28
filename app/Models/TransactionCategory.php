<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransactionCategory extends Model
{
    public const TYPES = ['income', 'expense'];
    public const TREATMENTS = ['operating', 'owner_settlement', 'management_only'];

    /** Statement lines that are printed as itemised lists, so rows need a description. */
    public const ITEMIZED_LINES = ['misc', 'owner_other'];

    protected $fillable = [
        'name', 'slug', 'type', 'treatment', 'statement_line', 'owner_addback',
        'requires_monthly_entry', 'is_system_locked', 'is_active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'owner_addback' => 'boolean',
            'requires_monthly_entry' => 'boolean',
            'is_system_locked' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function rules(): HasMany
    {
        return $this->hasMany(FinancialRule::class, 'category_id');
    }

    public function ledgerTransactions(): HasMany
    {
        return $this->hasMany(LedgerTransaction::class, 'category_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}