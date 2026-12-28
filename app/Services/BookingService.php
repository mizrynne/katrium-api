<?php

namespace App\Services;

use App\Events\BookingChanged;
use App\Exceptions\BookingOverlapException;
use App\Exceptions\BookingRuleException;
use App\Jobs\PushBookingToBeds24Job;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\Unit;
use App\Models\User;
use App\Services\GuestService;
use App\Services\Pricing\BookingPricingService;
use App\Support\Money;
use App\Support\StayTime;
use App\Support\PartnerScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BookingService
{
    private const OTA_LOCKED_FIELDS = ['unit_id', 'check_in', 'check_out', 'status', 'total_price'];

    private const SYNC_FIELDS = [
        'unit_id', 'check_in', 'check_out', 'status', 'num_adults', 'num_children', 'total_price', 'deposit', 'guest_id',
    ];

    public function __construct(
        private readonly GuestService $guests,
        private readonly LedgerPostingService $ledger,
        private readonly BookingPricingService $pricing,
    ) {}

    public function paginate(User $user, array $filters): LengthAwarePaginator
    {
        $query = Booking::query()
            ->with([
                'unit:id,name,property_id',
                'guest' => fn ($q) => $q
                        ->select('id', 'first_name', 'last_name', 'email', 'phone', 'mobile', 'tag', 'is_blacklisted', 'blacklist_reason', 'blacklisted_at')
                        ->withCompletedStays(),
            ])
            ->visibleTo($user);

        $query
            ->when($filters['unit_id'] ?? null, fn (Builder $q, $v) => $q->where('unit_id', $v))
            ->when($filters['guest_id'] ?? null, fn (Builder $q, $v) => $q->where('guest_id', $v))
            ->when($filters['status'] ?? null, fn (Builder $q, $v) => $q->whereIn('status', Arr::wrap($v)))
            ->when($filters['ota_source'] ?? null, fn (Builder $q, $v) => $q->where('ota_source', $v))
            ->when($filters['sync_status'] ?? null, fn (Builder $q, $v) => $q->where('sync_status', $v))
            ->when($filters['property_id'] ?? null, fn (Builder $q, $v) => $q->whereHas('unit', fn (Builder $u) => $u->where('property_id', $v)))
            ->when($filters['from'] ?? null, fn (Builder $q, $v) => $q->where('check_out', '>', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, $v) => $q->where('check_in', '<', Carbon::parse($v)->endOfDay()))
            ->when($filters['search'] ?? null, function (Builder $q, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(function (Builder $w) use ($like) {
                    $w->where('channel_confirmation_code', 'ilike', $like)
                        ->orWhere('api_reference', 'ilike', $like)
                        ->orWhere('beds24_booking_id', 'ilike', $like)
                        ->orWhereHas('guest', fn (Builder $g) => $g
                            ->where('first_name', 'ilike', $like)
                            ->orWhere('last_name', 'ilike', $like)
                            ->orWhere('email', 'ilike', $like));
                });
            });

        $sort = $filters['sort'] ?? 'check_in';

        return $query
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();
    }

    public function isVisibleTo(Booking $booking, User $user): bool
    {
        return ! PartnerScope::applies($user)
            || $booking->unit()->where('partner_id', $user->getKey())->exists();
    }

    private function isManualSource(string $otaSource): bool
    {
        return in_array($otaSource, config('beds24.manual_ota_sources', ['direct']), true);
    }

    public function create(array $data): Booking
    {
        $unit = Unit::with('property')->findOrFail($data['unit_id']);

        if (! $unit->is_active) {
            $message = 'Inactive or archived units cannot accept bookings.';
            throw new BookingRuleException($message, 'unit_inactive', ['unit_id' => [$message]]);
        }

        $checkIn = $this->toStayTime($unit, $data['check_in'], 'in');
        $checkOut = $this->toStayTime($unit, $data['check_out'], 'out');
        $this->assertValidStay($checkIn, $checkOut);

        $otaSource = $data['ota_source'] ?? 'direct';
        $isManual = $this->isManualSource($otaSource);
        
        $this->assertPetDetails($data['pet_details'] ?? null, (int) ($data['num_pets'] ?? 0));
        $price = $isManual ? $this->priceDirect($unit, $checkIn, $checkOut, $data) : null;
        
        $booking = DB::transaction(function () use ($data, $unit, $checkIn, $checkOut, $otaSource, $isManual, $price) {
            $guest = $this->resolveGuest($data);
        
            $booking = new Booking([
                'unit_id' => $unit->id,
                'guest_id' => $guest?->id,
                'ota_source' => $otaSource,
                'sync_status' => $isManual ? 'pending' : 'not_applicable',
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'num_adults' => $data['num_adults'] ?? 1,
                'num_children' => $data['num_children'] ?? 0,
                'num_infants' => $data['num_infants'] ?? 0,
                'num_pets' => $data['num_pets'] ?? 0,
                'pet_details' => $data['pet_details'] ?? null,
                'vehicle_details' => $data['vehicle_details'] ?? null,
                'status' => $data['status'] ?? 'confirmed',
                'total_price' => $price['total'] ?? $data['total_price'],
                'price_source' => $price['source'] ?? 'channel',
                'price_breakdown' => $price['breakdown'] ?? null,
                'price_override_reason' => $price['reason'] ?? null,
                'amount_paid' => $data['amount_paid'] ?? 0,
                'deposit' => $data['deposit'] ?? 0,
            ]);

            $this->persist($booking);

            if ($isManual) {
                $booking->forceFill(['api_reference' => config('beds24.api_reference_prefix').$booking->id])->save();
            }

            $this->ledger->syncBookingSafely($booking);
            return $booking;
        });

        $this->dispatchPush($booking);
        BookingChanged::dispatch($booking, 'created');

        return $this->hydrate($booking);
    }

    public function update(Booking $booking, array $data): Booking
    {
        $isDirect = $this->isManualSource($booking->ota_source);

        if (! $isDirect) {
            $locked = $this->changedLockedFields($booking, $data);
            if ($locked) {
                throw new BookingRuleException(
                    "Bookings imported from {$booking->ota_source} are managed by the channel and cannot be edited here: ".implode(', ', $locked).'.',
                    'ota_booking_locked',
                    collect($locked)->mapWithKeys(fn ($f) => [$f => ['This field is managed by the originating channel.']])->all(),
                );
            }
        }

        $booking->loadMissing('unit.property');
        $unit = (isset($data['unit_id']) && (int) $data['unit_id'] !== $booking->unit_id)
            ? Unit::with('property')->findOrFail($data['unit_id'])
            : $booking->unit;

        $unitChanged = isset($data['unit_id']) && (int) $data['unit_id'] !== (int) $booking->unit_id;

        if ($unitChanged && ! $unit->is_active) {
            $message = 'Inactive or archived units cannot accept bookings.';
            throw new BookingRuleException($message, 'unit_inactive', ['unit_id' => [$message]]);
        }

        $attributes = Arr::only($data, [
            'num_adults', 'num_children', 'num_infants', 'num_pets', 'status', 'total_price', 'amount_paid', 'deposit',
            'pet_details', 'vehicle_details',
        ]);

        if (isset($data['unit_id'])) {
            $attributes['unit_id'] = $unit->id;
        }
        if (isset($data['check_in'])) {
            $attributes['check_in'] = $this->toStayTime($unit, $data['check_in'], 'in');
        }
        if (isset($data['check_out'])) {
            $attributes['check_out'] = $this->toStayTime($unit, $data['check_out'], 'out');
        }

        $this->assertValidStay(
            $attributes['check_in'] ?? $booking->check_in,
            $attributes['check_out'] ?? $booking->check_out,
        );

        $this->assertPetDetails(
            array_key_exists('pet_details', $data) ? $data['pet_details'] : $booking->pet_details,
            (int) ($attributes['num_pets'] ?? $booking->num_pets),
        );

        if ($isDirect) {
            $attributes = $this->repriceDirect($booking, $unit, $attributes, $data);
        }

        $previousUnitId = $booking->unit_id;

        DB::transaction(function () use ($booking, $attributes, $data, $isDirect) {
            if ($guest = $this->resolveGuest($data)) {
                $attributes['guest_id'] = $guest->id;
            }

            $booking->fill($attributes);

            if ($isDirect && $booking->isDirty(self::SYNC_FIELDS)) {
                $booking->sync_status = 'pending';
                $booking->sync_error = null;
            }
            $this->persist($booking);

            $this->ledger->syncBookingSafely($booking);
        });

        if ($booking->sync_status === 'pending') {
            $this->dispatchPush($booking);
        }
        BookingChanged::dispatch($booking, 'updated', $previousUnitId !== $booking->unit_id ? $previousUnitId : null);

        return $this->hydrate($booking);
    }

    public function cancel(Booking $booking): Booking
    {
        if (! $this->isManualSource($booking->ota_source)) {
            throw new BookingRuleException(
                "Bookings from {$booking->ota_source} must be cancelled on that channel; KatriuM will receive the cancellation automatically.",
                'ota_cancellation_not_allowed',
            );
        }

        if ($booking->status === 'canceled') {
            return $this->hydrate($booking); // idempotent
        }

        DB::transaction(function () use ($booking) {
            $booking->fill(['status' => 'canceled', 'sync_status' => 'pending', 'sync_error' => null]);
            $this->persist($booking);
            $this->ledger->syncBookingSafely($booking);
        });

        $this->dispatchPush($booking);
        BookingChanged::dispatch($booking, 'cancelled');

        return $this->hydrate($booking);
    }

    /**
     * @param  array  $n  output of Beds24SyncService::parseInboundWebhook()
     * @return array{booking: ?Booking, action: string}
     */
    public function applyInbound(array $n, ?Guest $guest): array
    {
        $existing = Booking::query()
            ->where(function (Builder $q) use ($n) {
                $q->where('beds24_booking_id', $n['beds24_booking_id']);
                if ($n['local_booking_id']) {
                    $q->orWhere('id', $n['local_booking_id']);
                }
            })
            ->lockForUpdate()
            ->first();

        $previousUnitId = $existing?->unit_id;
            
        if ($existing && $this->isStale($existing, $n)) {
            return ['booking' => $existing, 'action' => 'ignored_stale'];
        }

        if ($n['intent'] === 'cancel') {
            if (! $existing) {
                return ['booking' => null, 'action' => 'ignored_unknown_cancellation'];
            }

            $existing->fill([
                'beds24_booking_id' => $n['beds24_booking_id'],
                'status' => $n['status'],
                'beds24_status' => $n['status_code'],
                'sync_status' => 'synced',
                'sync_error' => null,
                'last_synced_at' => now(),
                'channel_data' => $n['channel_data'],
            ]);
            $this->persist($existing);

            $this->ledger->syncBookingSafely($existing);

            BookingChanged::dispatch($existing, 'cancelled');

            return ['booking' => $existing, 'action' => 'cancelled'];
        }

        $unit = Unit::with('property')->where('beds24_room_id', $n['room_id'])->first();
        if (! $unit) {
            throw new BookingRuleException(
                "No KatriuM unit is mapped to Beds24 roomId {$n['room_id']}.",
                'unit_not_mapped',
            );
        }

        $checkIn = $this->toStayTime($unit, $n['arrival'], 'in');
        $checkOut = $this->toStayTime($unit, $n['departure'], 'out');

        if ($existing && $existing->check_in->toDateString() === $n['arrival']) {
            $checkIn = $existing->check_in;
        }
        if ($existing && $existing->check_out->toDateString() === $n['departure']) {
            $checkOut = $existing->check_out;
        }

        $this->assertValidStay($checkIn, $checkOut);

        $attributes = [
            'unit_id' => $unit->id,
            'guest_id' => $guest?->id ?? $existing?->guest_id,
            'beds24_booking_id' => $n['beds24_booking_id'],
            'api_reference' => $n['api_reference'] ?? $existing?->api_reference,
            'channel_confirmation_code' => $n['channel_confirmation_code'] ?? $existing?->channel_confirmation_code,
            'ota_source' => $n['ota_source'],
            'sync_status' => 'synced',
            'sync_error' => null,
            'last_synced_at' => now(),
            'channel_data' => $n['channel_data'],
            'commission_amount' => $n['commission'],
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'num_adults' => $n['num_adults'],
            'num_children' => $n['num_children'],
            'status' => $n['status'],
            'beds24_status' => $n['status_code'],
            'total_price' => $n['total_price'],
            'deposit' => $n['deposit'],
        ];

        if ($existing) {
            if ($existing->price_source !== 'channel' && Money::cents($n['total_price']) !== Money::cents($existing->total_price)) {
                // Beds24 changed a price we computed: from now on the channel owns it.
                $attributes += ['price_source' => 'channel', 'price_breakdown' => null, 'price_override_reason' => null];
            }

            $existing->fill($attributes);
            $this->persist($existing);
            $booking = $existing;
            $action = 'updated';
        } else {
            $booking = new Booking($attributes + ['amount_paid' => 0]);
            $this->persist($booking);
            $action = 'created';
        }

        $this->ledger->syncBookingSafely($booking);

        BookingChanged::dispatch(
            $booking,
            $action,
            $previousUnitId !== null && $previousUnitId !== $booking->unit_id ? $previousUnitId : null,
        );

        return ['booking' => $booking, 'action' => $action];
    }

    /**
     * Channel-managed fields the caller actually changes. Echoing back the current value is not an edit,
     * so a full-object PUT can still record payments or operational details on an OTA booking.
     *
     * @return list<string>
     */
    private function changedLockedFields(Booking $booking, array $data): array
    {
        $booking->loadMissing('unit.property');
        $unit = $booking->unit;
        $wall = fn ($t) => $t->format('Y-m-d H:i:s');

        $changed = [];

        foreach (self::OTA_LOCKED_FIELDS as $field) {
            if (! array_key_exists($field, $data) || $data[$field] === null) {
                continue;
            }

            $differs = match ($field) {
                'unit_id' => (int) $data[$field] !== (int) $booking->unit_id,
                'status' => $data[$field] !== $booking->status,
                'total_price' => Money::cents($data[$field]) !== Money::cents($booking->total_price),
                'check_in' => $wall(StayTime::parse($unit, $data[$field], 'in')) !== $wall($booking->check_in),
                'check_out' => $wall(StayTime::parse($unit, $data[$field], 'out')) !== $wall($booking->check_out),
            };

            if ($differs) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    private function persist(Booking $booking): void
    {
        try {
            DB::transaction(function () use ($booking): void {
                $this->assertNoFamilyOverlap($booking);
                $booking->save();
            });
        } catch (QueryException $e) {
            if (BookingOverlapException::causedBy($e)) {
                throw $this->overlapFor($booking);
            }
    
            throw $e;
        }
    }

    private function overlapFor(Booking $booking): BookingOverlapException
    {
        $conflict = Booking::query()
            ->where('unit_id', $booking->unit_id)
            ->whereNotIn('status', config('beds24.non_blocking_statuses'))
            ->when($booking->exists, fn (Builder $q) => $q->whereKeyNot($booking->getKey()))
            ->where('check_in', '<', $booking->check_out->copy()->addHour())
            ->where('check_out', '>', $booking->check_in->copy()->subHour())
            ->orderBy('check_in')
            ->first();

        if (! $conflict) {
            $message = 'The unit is not available for the requested dates.';

            return new BookingOverlapException($message, ['check_in' => [$message]]);
        }

        $message = sprintf(
            'The unit is already booked from %s to %s (booking #%d via %s). Choose different dates or another unit.',
            $conflict->check_in->format('Y-m-d H:i'),
            $conflict->check_out->format('Y-m-d H:i'),
            $conflict->id,
            $conflict->ota_source,
        );

        return new BookingOverlapException($message, ['check_in' => [$message], 'check_out' => [$message]], [
            'booking_id' => $conflict->id,
            'unit_id' => $conflict->unit_id,
            'check_in' => $conflict->check_in->format('Y-m-d\TH:i:s'),
            'check_out' => $conflict->check_out->format('Y-m-d\TH:i:s'),
            'ota_source' => $conflict->ota_source,
            'status' => $conflict->status,
        ]);
    }

    private function resolveGuest(array $data): ?Guest
    {
        if (! empty($data['guest_id'])) {
            return Guest::query()->findOrFail($data['guest_id']);
        }

        if (! empty($data['guest'])) {
            return $this->guests->resolveOrCreateGuest($data['guest']);
        }

        return null;
    }

    private function dispatchPush(Booking $booking): void
    {
        if ($this->isManualSource($booking->ota_source)) {
            PushBookingToBeds24Job::dispatch($booking->id);
        }
    }

    private function assertValidStay(\DateTimeInterface $checkIn, \DateTimeInterface $checkOut): void
    {
        if ($checkOut <= $checkIn) {
            $message = 'check_out must be after check_in.';

            throw new BookingRuleException($message, 'invalid_stay', ['check_out' => [$message]]);
        }
    }

    private function isStale(Booking $existing, array $n): bool
    {
        $previous = data_get($existing->channel_data, 'beds24_modified_time');

        return $previous && $n['modified_at']
            && Carbon::parse($n['modified_at'])->lt(Carbon::parse($previous));
    }

    private function toStayTime(Unit $unit, string $value, string $kind): Carbon
    {
        return StayTime::parse($unit, $value, $kind);
    }

    /** @return array{total: string, source: string, reason: ?string, breakdown: array<string, mixed>} */
    private function priceDirect(Unit $unit, Carbon $checkIn, Carbon $checkOut, array $data): array
    {
        $quote = $this->pricing->quote(
            $unit, $checkIn, $checkOut,
            (int) ($data['num_adults'] ?? 1), (int) ($data['num_children'] ?? 0),
            (int) ($data['num_infants'] ?? 0), (int) ($data['num_pets'] ?? 0),
        );

        return $this->settlePrice($quote, $data['total_price'] ?? null, $data['price_override_reason'] ?? null);
    }

    /**
     * A price equal to the quote (or none) is a quote; any other price is a manual override and must say why.
     *
     * @param  array{total_cents: int, breakdown: array<string, mixed>}  $quote
     * @return array{total: string, source: string, reason: ?string, breakdown: array<string, mixed>}
     */
    private function settlePrice(array $quote, mixed $given, ?string $reason): array
    {
        if ($given === null || Money::cents($given) === $quote['total_cents']) {
            return ['total' => Money::format($quote['total_cents']), 'source' => 'quote', 'reason' => null, 'breakdown' => $quote['breakdown']];
        }

        if (blank($reason)) {
            $message = 'total_price differs from the quote of '.Money::format($quote['total_cents']).'. Provide price_override_reason to confirm the manual price.';

            throw new BookingRuleException($message, 'price_override_reason_required', ['price_override_reason' => [$message]]);
        }

        return ['total' => Money::format(Money::cents($given)), 'source' => 'manual', 'reason' => trim($reason), 'breakdown' => $quote['breakdown']];
    }

    /**
     * Re-prices a direct booking only when something that drives the price changed (or staff set a new total).
     * Channel-owned prices are left alone unless staff set a total; manual prices keep their total.
     */
    private function repriceDirect(Booking $booking, Unit $unit, array $attributes, array $data): array
    {
        unset($attributes['total_price']);

        $checkIn = $attributes['check_in'] ?? $booking->check_in;
        $checkOut = $attributes['check_out'] ?? $booking->check_out;
        $counts = [
            (int) ($attributes['num_adults'] ?? $booking->num_adults),
            (int) ($attributes['num_children'] ?? $booking->num_children),
            (int) ($attributes['num_infants'] ?? $booking->num_infants),
            (int) ($attributes['num_pets'] ?? $booking->num_pets),
        ];

        // Stay times are stored as naive local wall-clock, so compare wall-clock, never instants.
        $wall = fn ($t) => $t->format('Y-m-d H:i:s');

        $inputsChanged = $unit->id !== (int) $booking->unit_id
            || $wall($checkIn) !== $wall($booking->check_in)
            || $wall($checkOut) !== $wall($booking->check_out)
            || $counts !== [(int) $booking->num_adults, (int) $booking->num_children, (int) $booking->num_infants, (int) $booking->num_pets];

        $given = ($data['total_price'] ?? null) === null ? null : Money::cents($data['total_price']);
        $totalChanged = $given !== null && $given !== Money::cents($booking->total_price);

        if (($booking->price_source === 'channel' && ! $totalChanged) || (! $inputsChanged && ! $totalChanged)) {
            if ($booking->price_source === 'manual' && filled($data['price_override_reason'] ?? null)) {
                $attributes['price_override_reason'] = trim($data['price_override_reason']);
            }

            return $attributes;
        }

        $quote = $this->pricing->quote($unit, $checkIn, $checkOut, ...$counts);

        if ($totalChanged) {
            $price = $this->settlePrice($quote, $data['total_price'], $data['price_override_reason'] ?? null);
        } elseif ($booking->price_source === 'quote') {
            $price = $this->settlePrice($quote, null, null);
        } else {
            $price = ['total' => null, 'source' => 'manual', 'reason' => $booking->price_override_reason, 'breakdown' => $quote['breakdown']];
        }

        if ($price['total'] !== null) {
            $attributes['total_price'] = $price['total'];
        }

        return $attributes + [
            'price_source' => $price['source'],
            'price_breakdown' => $price['breakdown'],
            'price_override_reason' => $price['reason'],
        ];
    }

    /** One details entry per pet at most: details can be filled in later, but never exceed the pets booked. */
    private function assertPetDetails(?array $details, int $numPets): void
    {
        if ($details !== null && count($details) > $numPets) {
            $message = 'pet_details lists '.count($details)." pets but num_pets is {$numPets}.";

            throw new BookingRuleException($message, 'pet_details_exceed_pets', ['pet_details' => [$message]]);
        }
    }

    /** The eager-load shape every BookingResource response expects (guest carries the computed total_stays). */
    public function hydrate(Booking $booking): Booking
    {
        return $booking->load([
            'unit',
            'guest' => fn ($q) => $q->withCompletedStays(),
        ]);
    }

    /**
     * Returns unit IDs in the same parent/child composite family, locked in ID order.
     *
     * @return list<int>
     */
    private function lockBookingUnitFamily(int $unitId): array
    {
        $unit = Unit::query()->select(['id', 'parent_id'])->findOrFail($unitId);

        $childIds = Unit::query()->where('parent_id', $unit->id)->pluck('id');

        $ids = collect([$unit->id])
            ->when($unit->parent_id, fn ($c) => $c->push($unit->parent_id))
            ->merge($childIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();

        Unit::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

        return $ids->all();
    }

    private function assertNoFamilyOverlap(Booking $booking): void
    {
        if (in_array($booking->status, config('beds24.non_blocking_statuses'), true)) {
            return;
        }

        $familyIds = $this->lockBookingUnitFamily((int) $booking->unit_id);
        $bufferStart = $booking->check_in->copy()->subHour();
        $bufferEnd = $booking->check_out->copy()->addHour();

        $conflict = Booking::query()
            ->whereIn('unit_id', $familyIds)
            ->whereNotIn('status', config('beds24.non_blocking_statuses'))
            ->when($booking->exists, fn (Builder $q) => $q->whereKeyNot($booking->getKey()))
            ->where('check_in', '<', $bufferEnd)
            ->where('check_out', '>', $bufferStart)
            ->orderBy('check_in')
            ->first();

        if (! $conflict) {
            return;
        }

        $message = (int) $conflict->unit_id === (int) $booking->unit_id
            ? sprintf(
                'The unit is already booked from %s to %s (booking #%d via %s). Choose different dates or another unit.',
                $conflict->check_in->format('Y-m-d H:i'),
                $conflict->check_out->format('Y-m-d H:i'),
                $conflict->id,
                $conflict->ota_source,
            )
            : sprintf(
                'Related unit #%d is already booked from %s to %s (booking #%d via %s), blocking composite availability.',
                $conflict->unit_id,
                $conflict->check_in->format('Y-m-d H:i'),
                $conflict->check_out->format('Y-m-d H:i'),
                $conflict->id,
                $conflict->ota_source,
            );

        throw new BookingOverlapException(
            $message,
            ['check_in' => [$message], 'check_out' => [$message]],
            [
                'booking_id' => $conflict->id,
                'unit_id' => $conflict->unit_id,
                'check_in' => $conflict->check_in->format('Y-m-d\TH:i:s'),
                'check_out' => $conflict->check_out->format('Y-m-d\TH:i:s'),
                'ota_source' => $conflict->ota_source,
                'status' => $conflict->status,
            ],
        );
    }
}