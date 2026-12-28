<?php

namespace App\Services;

use App\Exceptions\LedgerRuleException;
use App\Exceptions\ParkingOverlapException;
use App\Models\LedgerTransaction;
use App\Models\ParkingRental;
use App\Models\ParkingSlot;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Support\AuditMonth;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ParkingRentalService
{
    public const AUTO_VOID = 'Auto: parking rental no longer eligible';

    private const WITH = [
        'parkingSlot:id,property_id,unit_id,code,label,level,slot_number,default_daily_rate,default_monthly_rate',
        'parkingSlot.property:id,code,name',
        'parkingSlot.unit:id,code,owner_code,name',
        'booking:id,unit_id,check_in,check_out,status',
    ];

    public function __construct(private readonly PeriodLockService $locks) {}

    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $sort = $filters['sort'] ?? '-starts_at';

        return ParkingRental::query()
            ->visibleTo($actor)
            ->with(self::WITH)
            ->when(isset($filters['parking_slot_id']), fn (Builder $q) => $q->where('parking_slot_id', $filters['parking_slot_id']))
            ->when(isset($filters['property_id']), fn (Builder $q) => $q->whereHas('parkingSlot', fn (Builder $s) => $s->where('property_id', $filters['property_id'])))
            ->when(isset($filters['unit_id']), fn (Builder $q) => $q->whereHas('parkingSlot', fn (Builder $s) => $s->where('unit_id', $filters['unit_id'])))
            ->when(isset($filters['booking_id']), fn (Builder $q) => $q->where('booking_id', $filters['booking_id']))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(isset($filters['rental_type']), fn (Builder $q) => $q->where('rental_type', $filters['rental_type']))
            ->when(isset($filters['payment_status']), fn (Builder $q) => $q->where('payment_status', $filters['payment_status']))
            ->when(isset($filters['from']), fn (Builder $q) => $q->where('ends_at', '>', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $q) => $q->where('starts_at', '<', $filters['to']))
            ->when(filled($filters['search'] ?? null), function (Builder $q) use ($filters): void {
                $like = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->where('renter_name', 'ilike', $like)
                    ->orWhere('reference_no', 'ilike', $like)
                    ->orWhereRaw("COALESCE(vehicle_details->>'plate_number', '') ilike ?", [$like]));
            })
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->withQueryString();
    }

    public function show(User $actor, int $id): ParkingRental
    {
        return ParkingRental::query()
            ->visibleTo($actor)
            ->with(self::WITH)
            ->findOrFail($id);
    }

    public function create(User $actor, array $data): ParkingRental
    {
        return DB::transaction(function () use ($actor, $data): ParkingRental {
            $slot = ParkingSlot::query()->lockForUpdate()->findOrFail($data['parking_slot_id']);
            $startsAt = (string) $data['starts_at'];
            $endsAt = (string) $data['ends_at'];
            $this->assertValidDates($startsAt, $endsAt);

            $rentalType = (string) $data['rental_type'];
            $totalCents = $this->resolveTotalCents($slot, $rentalType, $startsAt, $endsAt, $data['total_amount'] ?? null);

            $rental = new ParkingRental(Arr::except($data, ['total_amount']) + [
                'total_amount' => Money::format($totalCents),
                'payment_status' => $data['payment_status'] ?? 'unpaid',
                'status' => 'confirmed',
            ]);

            $this->persist($rental);
            $this->syncRental($rental, $actor);

            return $rental->refresh()->load(self::WITH);
        });
    }

    public function update(User $actor, ParkingRental $rental, array $data): ParkingRental
    {
        return DB::transaction(function () use ($actor, $rental, $data): ParkingRental {
            $locked = ParkingRental::query()->lockForUpdate()->findOrFail($rental->getKey());

            $startsAt = (string) ($data['starts_at'] ?? $locked->starts_at->toDateString());
            $endsAt = (string) ($data['ends_at'] ?? $locked->ends_at->toDateString());
            $this->assertValidDates($startsAt, $endsAt);

            if (array_key_exists('total_amount', $data)) {
                $data['total_amount'] = Money::format(Money::cents($data['total_amount']));
            }

            $locked->fill($data);
            $this->persist($locked);
            $this->syncRental($locked, $actor);

            return $locked->refresh()->load(self::WITH);
        });
    }

    public function cancel(User $actor, ParkingRental $rental, ?string $reason = null): ParkingRental
    {
        return DB::transaction(function () use ($actor, $rental, $reason): ParkingRental {
            $locked = ParkingRental::query()->lockForUpdate()->findOrFail($rental->getKey());

            if ($locked->status === 'cancelled') {
                return $locked->load(self::WITH);
            }

            $notes = $locked->notes;
            if (filled($reason)) {
                $notes = filled($notes) ? $notes."\nCancelled: ".trim($reason) : 'Cancelled: '.trim($reason);
            }

            $locked->fill([
                'status' => 'cancelled',
                'notes' => $notes,
            ]);

            $this->persist($locked);
            $this->syncRental($locked, $actor);

            return $locked->refresh()->load(self::WITH);
        });
    }

    /**
     * Reconciles pk: ledger rows (and adj: reversals/residuals for locked unit-months)
     * for a single parking rental. Routing always uses $slot->unit_id, never $booking->unit_id.
     */
    public function syncRental(ParkingRental $rental, ?User $actor = null): void
    {
        /** @var ParkingRental|null $r */
        $r = ParkingRental::query()->lockForUpdate()->find($rental->getKey());
        if ($r === null) {
            return;
        }

        $slot = ParkingSlot::query()->findOrFail($r->parking_slot_id);
        $category = $this->parkingFeeCategory();
        $unitId = $slot->unit_id === null ? null : (int) $slot->unit_id;

        $pkPrefix = sprintf('pk:%d:', $r->id);
        $adjPrefix = sprintf('adj:pk:%d:', $r->id);

        $all = LedgerTransaction::query()
            ->where('parking_slot_id', $slot->id)
            ->whereIn('origin', ['rule', 'adjustment'])
            ->where(function (Builder $q) use ($pkPrefix, $adjPrefix): void {
                $q->where('source_key', 'like', $pkPrefix.'%')
                    ->orWhere('source_key', 'like', $adjPrefix.'%');
            })
            ->get();

        $system = $all->where('origin', '!=', 'adjustment');
        $current = $system->keyBy('source_key');
        $adjustments = $all->where('origin', 'adjustment')
            ->groupBy(fn (LedgerTransaction $row) => (string) data_get($row->meta, 'adjusts_key'));

        $lockedCache = [];
        $isLocked = function (?int $targetUnitId, string $month) use (&$lockedCache): bool {
            if ($targetUnitId === null) {
                return false;
            }

            return $lockedCache["{$targetUnitId}|{$month}"] ??= $this->locks->isLocked($targetUnitId, $month);
        };

        $effectiveAmount = function (LedgerTransaction $row) use ($adjustments): int {
            $base = $row->voided_at === null ? Money::cents($row->amount) : 0;
            $adj = (int) $adjustments->get((string) $row->source_key, collect())
                ->whereNull('voided_at')
                ->sum(fn (LedgerTransaction $a) => Money::cents($a->amount));

            return $base + $adj;
        };

        $resKey = sprintf('pk:%d:%d:%d:res', $r->id, $slot->id, $category->id);
        $resAdjustments = $adjustments->get($resKey, collect());
        $appliedRes = (int) $resAdjustments
            ->whereNull('voided_at')
            ->sum(fn (LedgerTransaction $a) => Money::cents($a->amount));

        $desired = [];
        $desiredRes = 0;
        $lastLockedMonth = null;

        // Track existing locked pk: rows so they stay pinned and never get double-reversed.
        $lockedEffectiveTotal = 0;
        foreach ($system as $row) {
            $rowMonth = $row->audit_month->toDateString();
            $rowUnitId = $row->unit_id === null ? null : (int) $row->unit_id;
            if (! $isLocked($rowUnitId, $rowMonth)) {
                continue;
            }

            $lockedEffectiveTotal += $effectiveAmount($row);
            if ($lastLockedMonth === null || $rowMonth > $lastLockedMonth) {
                $lastLockedMonth = $rowMonth;
            }

            if ($r->status === 'confirmed') {
                $eff = $effectiveAmount($row);
                $desired[$row->source_key] = $this->makeSpec(
                    $r,
                    $slot,
                    $category,
                    $rowMonth,
                    $row->transaction_date->toDateString(),
                    $eff,
                    $row->description,
                    $row->meta ?? [],
                    $actor,
                );
            }
        }

        $totalCents = Money::cents($r->total_amount);

        if ($r->status === 'confirmed' && $totalCents > 0) {
            $buckets = $this->bucketDays($r->starts_at->toDateString(), $r->ends_at->toDateString());
            $months = array_keys($buckets);
            $totalDays = array_sum(array_column($buckets, 'days'));
            $spanLabel = $this->spanLabel($r->starts_at->toDateString(), $r->ends_at->toDateString());
            $isMultiMonth = count($months) > 1;

            $openMonths = [];
            foreach ($months as $m) {
                if ($isLocked($unitId, $m)) {
                    if ($lastLockedMonth === null || $m > $lastLockedMonth) {
                        $lastLockedMonth = $m;
                    }
                    continue;
                }
                $openMonths[] = $m;
            }

            $residual = $totalCents - ($lockedEffectiveTotal + $appliedRes);

            if ($residual > 0 && $openMonths !== []) {
                $allocated = $this->allocateByDays($residual, $buckets, $openMonths);
                foreach ($allocated as $m => $mCents) {
                    $key = $this->key($r, $slot, $category, $m);
                    $existingRow = $current->get($key);

                    if ($existingRow?->voided_at !== null && ! $this->isAutoVoid($existingRow)) {
                        continue; // Respect manual staff void.
                    }

                    $b = $buckets[$m];
                    $desc = $this->description($slot, $r, $b, $totalDays, $spanLabel, $isMultiMonth);
                    $meta = [
                        'parking_rental_id' => $r->id,
                        'parking_slot_id' => $slot->id,
                        'booking_id' => $r->booking_id,
                        'rental_type' => $r->rental_type,
                        'starts_at' => $r->starts_at->toDateString(),
                        'ends_at' => $r->ends_at->toDateString(),
                        'days' => $b['days'],
                        'total_days' => $totalDays,
                        'day_start_idx' => $b['start_idx'],
                        'day_end_idx' => $b['end_idx'],
                    ];

                    $desired[$key] = $this->makeSpec(
                        $r,
                        $slot,
                        $category,
                        $m,
                        $b['last_day'],
                        $mCents,
                        $desc,
                        $meta,
                        $actor,
                    );
                }

                $desiredRes = $appliedRes;
            } else {
                // Negative residual or every rental month is locked: reconcile via residual adj: row.
                $desiredRes = $appliedRes + $residual;
            }
        }

        // Apply desired open rows (locked rows are skipped since they're pinned to effective amount).
        foreach ($desired as $key => $spec) {
            $row = $current->get($key);
            $specUnitId = $spec['unit_id'];

            if ($isLocked($specUnitId, $spec['audit_month'])) {
                $this->adjustLocked($r, $slot, $category, $key, $spec, $row, $adjustments->get($key, collect()), $actor);
                continue;
            }

            $this->upsert($key, $spec, $row);
        }

        // Auto-void removed open rows, or reverse removed locked rows with an adj: entry.
        foreach ($current as $key => $row) {
            if (isset($desired[$key]) || $row->voided_at !== null) {
                continue;
            }

            $rowMonth = $row->audit_month->toDateString();
            $rowUnitId = $row->unit_id === null ? null : (int) $row->unit_id;

            if ($isLocked($rowUnitId, $rowMonth)) {
                $this->adjustLocked($r, $slot, $category, $key, null, $row, $adjustments->get($key, collect()), $actor);
                continue;
            }

            $row->forceFill([
                'voided_at' => now(),
                'void_reason' => self::AUTO_VOID,
            ])->save();
        }

        // Post residual adjustment delta (e.g., partial refund after lock, or reversal on cancel).
        if ($desiredRes !== $appliedRes) {
            $delta = $desiredRes - $appliedRes;
            $anchorMonth = $lastLockedMonth ?? AuditMonth::normalize($r->starts_at);
            $landingMonth = $unitId !== null
                ? $this->locks->earliestOpenAfter($unitId, $anchorMonth)
                : AuditMonth::current();

            LedgerTransaction::query()->create([
                'unit_id' => $slot->unit_id,
                'parking_slot_id' => $slot->id,
                'property_id' => $slot->property_id,
                'booking_id' => null,
                'category_id' => $category->id,
                'type' => $category->type,
                'treatment' => 'operating',
                'origin' => 'adjustment',
                'source_key' => 'adj:'.$resKey.':'.($resAdjustments->count() + 1),
                'description' => sprintf(
                    'Adjustment: parking rental #%d (%s) updated after %s was approved',
                    $r->id,
                    $slot->code,
                    Carbon::parse($anchorMonth)->format('F Y'),
                ),
                'unit_amount' => Money::format($delta),
                'quantity' => '1.00',
                'amount' => Money::format($delta),
                'transaction_date' => now(config('katrium.timezone'))->toDateString(),
                'audit_month' => $landingMonth,
                'adjusts_audit_month' => $anchorMonth,
                'meta' => [
                    'adjusts_key' => $resKey,
                    'parking_rental_id' => $r->id,
                    'parking_slot_id' => $slot->id,
                    'booking_id' => $r->booking_id,
                ],
                'created_by' => $actor?->getKey(),
            ]);
        }
    }

    // ---------------------------------------------------------------------
    // Option A day bucketing & centavo proration
    // ---------------------------------------------------------------------

    /**
     * Buckets half-open [starts_at, ends_at) calendar days by month without DST drift.
     *
     * @return array<string, array{days: int, first_day: string, last_day: string, start_idx: int, end_idx: int}>
     */
    private function bucketDays(string $startsAt, string $endsAt): array
    {
        $cursor = Carbon::createFromFormat('!Y-m-d', $startsAt, 'UTC');
        $end = Carbon::createFromFormat('!Y-m-d', $endsAt, 'UTC');
        $buckets = [];
        $idx = 0;

        while ($cursor->lt($end)) {
            $idx++;
            $day = $cursor->toDateString();
            $month = substr($day, 0, 7).'-01';

            if (! isset($buckets[$month])) {
                $buckets[$month] = [
                    'days' => 1,
                    'first_day' => $day,
                    'last_day' => $day,
                    'start_idx' => $idx,
                    'end_idx' => $idx,
                ];
            } else {
                $buckets[$month]['days']++;
                $buckets[$month]['last_day'] = $day;
                $buckets[$month]['end_idx'] = $idx;
            }

            $cursor->addDay();
        }

        return $buckets;
    }

    /**
     * Integer-centavo allocation proportional to days, putting the exact remainder on the last month.
     *
     * @param  array<string, array{days: int}>  $buckets
     * @param  list<string>  $months
     * @return array<string, int>
     */
    private function allocateByDays(int $totalCents, array $buckets, array $months): array
    {
        $totalDays = array_sum(array_map(fn (string $m) => $buckets[$m]['days'], $months));
        $lastIdx = count($months) - 1;
        $allocated = 0;
        $result = [];

        foreach ($months as $i => $m) {
            if ($i === $lastIdx) {
                $share = $totalCents - $allocated;
            } elseif ($totalDays > 0) {
                $share = intdiv($totalCents, $totalDays) * $buckets[$m]['days'];
            } else {
                $share = 0;
            }

            $result[$m] = $share;
            $allocated += $share;
        }

        return $result;
    }

    private function resolveTotalCents(
        ParkingSlot $slot,
        string $rentalType,
        string $startsAt,
        string $endsAt,
        mixed $givenAmount,
    ): int {
        if ($givenAmount !== null) {
            return Money::cents($givenAmount);
        }

        if ($rentalType === 'daily') {
            $days = $this->dayCount($startsAt, $endsAt);

            return $days * Money::cents($slot->default_daily_rate);
        }

        if ($rentalType === 'monthly' && $slot->default_monthly_rate !== null) {
            return Money::cents($slot->default_monthly_rate);
        }

        $message = 'total_amount is required for this rental type or when the slot has no default monthly rate.';

        throw new LedgerRuleException($message, 'total_amount_required', ['total_amount' => [$message]]);
    }

    private function dayCount(string $startsAt, string $endsAt): int
    {
        $in = Carbon::createFromFormat('!Y-m-d', $startsAt, 'UTC');
        $out = Carbon::createFromFormat('!Y-m-d', $endsAt, 'UTC');

        return (int) $in->diffInDays($out);
    }

    // ---------------------------------------------------------------------
    // Ledger helpers
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function makeSpec(
        ParkingRental $r,
        ParkingSlot $slot,
        TransactionCategory $c,
        string $month,
        string $date,
        int $amountCents,
        ?string $description,
        array $meta,
        ?User $actor,
    ): array {
        return [
            'unit_id' => $slot->unit_id,
            'parking_slot_id' => $slot->id,
            'property_id' => $slot->property_id,
            'booking_id' => null,
            'category_id' => $c->id,
            'type' => $c->type,
            'treatment' => 'operating',
            'origin' => 'rule',
            'description' => $description,
            'unit_amount' => Money::format($amountCents),
            'quantity' => '1.00',
            'amount' => Money::format($amountCents),
            'transaction_date' => $date,
            'audit_month' => $month,
            'channel' => null,
            'meta' => $meta,
            'created_by' => $actor?->getKey(),
        ];
    }

    private function upsert(string $key, array $spec, ?LedgerTransaction $row): void
    {
        if ($row === null) {
            LedgerTransaction::query()->create($spec + ['source_key' => $key]);

            return;
        }

        if ($row->voided_at !== null) {
            if (! $this->isAutoVoid($row)) {
                return;
            }

            $row->voided_at = null;
            $row->void_reason = null;

            if ($row->is_overridden) {
                $row->save();

                return;
            }
        } elseif ($row->is_overridden) {
            return;
        }

        $row->fill(Arr::only($spec, [
            'description', 'unit_amount', 'quantity', 'amount', 'transaction_date', 'meta',
        ]))->save();
    }

    private function adjustLocked(
        ParkingRental $r,
        ParkingSlot $slot,
        TransactionCategory $category,
        string $key,
        ?array $spec,
        ?LedgerTransaction $row,
        Collection $adjustments,
        ?User $actor,
    ): void {
        $desired = $spec ? Money::cents($spec['amount']) : 0;
        $base = ($row && $row->voided_at === null) ? Money::cents($row->amount) : 0;
        $applied = (int) $adjustments->whereNull('voided_at')
            ->sum(fn (LedgerTransaction $a) => Money::cents($a->amount));
        $delta = $desired - ($base + $applied);

        if ($delta === 0) {
            return;
        }

        $unitId = $spec['unit_id'] ?? $row?->unit_id;
        $month = $spec['audit_month'] ?? $row->audit_month->toDateString();
        $landingMonth = $unitId !== null
            ? $this->locks->earliestOpenAfter((int) $unitId, $month)
            : AuditMonth::current();

        LedgerTransaction::query()->create([
            'unit_id' => $unitId,
            'parking_slot_id' => $slot->id,
            'property_id' => $slot->property_id,
            'booking_id' => null,
            'category_id' => $category->id,
            'type' => $category->type,
            'treatment' => $row?->treatment ?? 'operating',
            'origin' => 'adjustment',
            'source_key' => 'adj:'.$key.':'.($adjustments->count() + 1),
            'description' => sprintf(
                'Adjustment: parking rental #%d (%s) changed after %s was approved',
                $r->id,
                $slot->code,
                Carbon::parse($month)->format('F Y'),
            ),
            'unit_amount' => Money::format($delta),
            'quantity' => '1.00',
            'amount' => Money::format($delta),
            'transaction_date' => now(config('katrium.timezone'))->toDateString(),
            'audit_month' => $landingMonth,
            'adjusts_audit_month' => $month,
            'meta' => [
                'adjusts_key' => $key,
                'parking_rental_id' => $r->id,
                'parking_slot_id' => $slot->id,
                'booking_id' => $r->booking_id,
            ],
            'created_by' => $actor?->getKey(),
        ]);
    }

    private function persist(ParkingRental $rental): void
    {
        try {
            // Inner transaction creates a SAVEPOINT so overlapFor() can query pgsql after a 23P01.
            DB::transaction(fn () => $rental->save());
        } catch (QueryException $e) {
            if (ParkingOverlapException::causedBy($e)) {
                throw $this->overlapFor($rental);
            }

            throw $e;
        }
    }

    private function overlapFor(ParkingRental $rental): ParkingOverlapException
    {
        $conflict = ParkingRental::query()
            ->where('parking_slot_id', $rental->parking_slot_id)
            ->where('status', 'confirmed')
            ->when($rental->exists, fn (Builder $q) => $q->whereKeyNot($rental->getKey()))
            ->where('starts_at', '<', $rental->ends_at->toDateString())
            ->where('ends_at', '>', $rental->starts_at->toDateString())
            ->orderBy('starts_at')
            ->first();

        if (! $conflict) {
            $message = 'This parking slot is not available for the requested dates.';

            return new ParkingOverlapException($message, ['starts_at' => [$message]]);
        }

        $message = sprintf(
            'This parking slot is already rented from %s to %s (rental #%d). Choose different dates or another slot.',
            $conflict->starts_at->toDateString(),
            $conflict->ends_at->toDateString(),
            $conflict->id,
        );

        return new ParkingOverlapException(
            $message,
            ['starts_at' => [$message], 'ends_at' => [$message]],
            [
                'parking_rental_id' => $conflict->id,
                'parking_slot_id' => $conflict->parking_slot_id,
                'starts_at' => $conflict->starts_at->toDateString(),
                'ends_at' => $conflict->ends_at->toDateString(),
                'status' => $conflict->status,
            ],
        );
    }

    private function assertValidDates(string $startsAt, string $endsAt): void
    {
        if ($endsAt <= $startsAt) {
            $message = 'ends_at must be after starts_at.';

            throw new LedgerRuleException($message, 'invalid_rental_dates', ['ends_at' => [$message]]);
        }
    }

    private function key(ParkingRental $r, ParkingSlot $slot, TransactionCategory $c, string $month): string
    {
        return sprintf('pk:%d:%d:%d:%s', $r->id, $slot->id, $c->id, substr($month, 0, 7));
    }

    private function isAutoVoid(LedgerTransaction $row): bool
    {
        return str_starts_with((string) $row->void_reason, 'Auto:');
    }

    private function spanLabel(string $startsAt, string $endsAt): string
    {
        $in = Carbon::createFromFormat('!Y-m-d', $startsAt, 'UTC');
        $out = Carbon::createFromFormat('!Y-m-d', $endsAt, 'UTC');

        if ($in->year !== $out->year) {
            return $in->format('M j, Y').'–'.$out->format('M j, Y');
        }

        if ($in->month !== $out->month) {
            return $in->format('M j').'–'.$out->format('M j');
        }

        return $in->format('M j').'–'.$out->format('j');
    }

    /** @param array{days: int, start_idx: int, end_idx: int} $bucket */
    private function description(
        ParkingSlot $slot,
        ParkingRental $r,
        array $bucket,
        int $totalDays,
        string $spanLabel,
        bool $isMultiMonth,
    ): string {
        $base = "Parking {$slot->code} · {$r->renter_name}";

        if (! $isMultiMonth) {
            return Str::limit("{$base} · {$spanLabel}", 255, '');
        }

        $prefix = $bucket['start_idx'] === $bucket['end_idx']
            ? "Day {$bucket['start_idx']} of {$totalDays}"
            : "Days {$bucket['start_idx']}–{$bucket['end_idx']} of {$totalDays}";

        return Str::limit("{$base} · {$prefix} · {$spanLabel}", 255, '');
    }

    private function parkingFeeCategory(): TransactionCategory
    {
        $category = TransactionCategory::query()
            ->whereIn('slug', ['parking-fee', 'parking-rental'])
            ->get()
            ->sortBy(fn (TransactionCategory $c) => $c->slug === 'parking-fee' ? 0 : 1)
            ->first();

        return $category
            ?? throw new RuntimeException("Transaction category 'parking-fee' is missing. Run TransactionCategoriesSeeder.");
    }
}