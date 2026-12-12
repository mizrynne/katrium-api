<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GuestTag;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Guest extends Model
{
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'phone',
        'mobile',
        'country',
        'tag',
        'notes',
    ];

    /** Mirrors the column defaults on the guests table so fresh instances serialize correctly. */
    protected $attributes = [
        'tag' => 'regular',
    ];

    protected function casts(): array
    {
        return [
            'tag' => GuestTag::class,
        ];
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $name = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));

            return $name === '' ? null : $name;
        });
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function violations(): HasMany
    {
        return $this->hasMany(GuestViolation::class);
    }

    public function scopeWithCompletedStays(Builder $query): Builder
    {
        return $query->withCount(['bookings as total_stays' => fn (Builder $b) => $b->completed()]);
    }

    /** Operating income rows posted against this guest's bookings. */
    public function ledgerIncome(): HasManyThrough
    {
        return $this->hasManyThrough(LedgerTransaction::class, Booking::class)
            ->where('ledger_transactions.treatment', 'operating')
            ->where('ledger_transactions.type', 'income')
            ->whereNull('ledger_transactions.voided_at');
    }

    /** "Realised so far": dated today or earlier in the business timezone (a stay's rows are dated at check-out). */
    public static function realizedIncome(): Closure
    {
        return fn ($query) => $query->where(
            'ledger_transactions.transaction_date', '<=', now(config('katrium.timezone'))->toDateString()
        );
    }
}
