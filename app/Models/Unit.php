<?php

namespace App\Models;

use App\Support\PartnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Support\CodeGenerator;

class Unit extends Model
{
    public const PET_FEE_TYPES = ['flat_per_booking', 'flat_per_night', 'flat_per_pet', 'per_pet_per_night'];

    protected $fillable = [
        'property_id',
        'parent_id',
        'name',
        'unit_number',
        'owner_code',
        'base_rate',
        'base_pax',
        'extra_pax_rate',
        'infant_capacity',
        'allows_pets',
        'pet_capacity',
        'pet_rate',
        'pet_fee_type',
        'beds24_room_id',
        'qty',
        'capacity',
        'max_adults',
        'max_children',
        'is_active',
        'partner_id',
        'partner_share_percent',
    ];

    protected function casts(): array
    {
        return [
            'property_id'  => 'integer',
            'parent_id'    => 'integer',
            'partner_id'   => 'integer',
            'qty'          => 'integer',
            'capacity'     => 'integer',
            'max_adults'   => 'integer',
            'max_children' => 'integer',
            'is_active'    => 'boolean',
            'base_rate' => 'decimal:2',
            'base_pax' => 'integer',
            'extra_pax_rate' => 'decimal:2',
            'infant_capacity' => 'integer',
            'allows_pets' => 'boolean',
            'pet_capacity' => 'integer',
            'pet_rate' => 'decimal:2',
            'partner_share_percent' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Unit $unit): void {
            $property = Property::query()->findOrFail($unit->property_id);

            if (blank($unit->unit_number)) {
                $unit->unit_number = CodeGenerator::uniqueUnitNumber($property->id, $unit->name);
            }

            $unit->code = "{$property->code}-{$unit->unit_number}";

            if (blank($unit->owner_code)) {
                $unit->owner_code = CodeGenerator::ownerCode($unit->partner_id ? User::query()->find($unit->partner_id) : null);
            }
        });
    }

    public function getDisplayCodeAttribute(): string
    {
        return "{$this->owner_code}-{$this->code}";
    }

    /**
     * Pricing fields a direct booking cannot be quoted without. Empty = the unit is ready.
     *
     * @return list<string>
     */
    public function missingDirectBookingConfig(): array
    {
        $missing = [];

        foreach (['base_rate', 'base_pax', 'extra_pax_rate'] as $field) {
            if ($this->getAttribute($field) === null) {
                $missing[] = $field;
            }
        }

        if ($this->allows_pets) {
            foreach (['pet_rate', 'pet_fee_type'] as $field) {
                if ($this->getAttribute($field) === null) {
                    $missing[] = $field;
                }
            }
            if ((int) $this->pet_capacity < 1) {
                $missing[] = 'pet_capacity';
            }
        }

        return $missing;
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! PartnerScope::applies($user)) {
            return $query;
        }

        return $query->where($query->getModel()->qualifyColumn('partner_id'), $user->getKey());
    }

    public function hasAncestor(int $ancestorId): bool
    {
        $seen    = [];
        $current = $this;

        while ($current->parent_id !== null && ! in_array($current->parent_id, $seen, true)) {
            if ($current->parent_id === $ancestorId) {
                return true;
            }

            $seen[]  = $current->parent_id;
            $current = self::query()->find($current->parent_id);

            if ($current === null) {
                return false;
            }
        }

        return false;
    }
}