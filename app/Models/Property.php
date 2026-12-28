<?php

namespace App\Models;

use App\Support\PartnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Support\CodeGenerator;

class Property extends Model
{
    protected $fillable = [
        'beds24_id',
        'code',
        'name',
        'base_rate',
        'currency',
        'timezone',
        'address',
        'city',
        'state',
        'zip',
        'country',
        'latitude',
        'longitude',
        'check_in_time',
        'check_out_time',
        'allows_parking',
        'has_parking_outside',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'latitude'  => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_active' => 'boolean',
            'allows_parking' => 'boolean',
            'has_parking_outside' => 'boolean',
            'base_rate' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Property $property): void {
            if (blank($property->code)) {
                $property->code = CodeGenerator::uniquePropertyCode($property->name);
            }
        });
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! PartnerScope::applies($user)) {
            return $query;
        }

        return $query->whereHas(
            'units',
            fn (Builder $q) => $q->where('partner_id', $user->getKey())
        );
    }
}