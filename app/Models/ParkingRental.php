<?php

namespace App\Models;

use App\Support\PartnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ParkingRental extends Model
{
    public const RENTAL_TYPES = ['daily', 'monthly', 'custom'];

    public const PAYMENT_STATUSES = ['unpaid', 'partial', 'paid'];

    public const STATUSES = ['confirmed', 'cancelled'];

    protected $fillable = [
        'parking_slot_id',
        'booking_id',
        'renter_name',
        'renter_contact',
        'vehicle_details',
        'rental_type',
        'starts_at',
        'ends_at',
        'total_amount',
        'payment_status',
        'payment_method',
        'reference_no',
        'status',
        'notes',
    ];

    protected $attributes = [
        'rental_type' => 'daily',
        'payment_status' => 'unpaid',
        'status' => 'confirmed',
    ];

    protected function casts(): array
    {
        return [
            'parking_slot_id' => 'integer',
            'booking_id' => 'integer',
            'vehicle_details' => 'array',
            'starts_at' => 'date',
            'ends_at' => 'date',
            'total_amount' => 'decimal:2',
        ];
    }

    public function parkingSlot(): BelongsTo
    {
        return $this->belongsTo(ParkingSlot::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! PartnerScope::applies($user)) {
            return $query;
        }

        return $query->whereHas('parkingSlot', fn (Builder $q) => $q->visibleTo($user));
    }
}