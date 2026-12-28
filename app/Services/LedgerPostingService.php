<?php

namespace App\Services;

use App\Jobs\SyncBookingLedgerJob;
use App\Models\Booking;
use App\Models\FinancialRule;
use App\Models\LedgerTransaction;
use App\Models\TransactionCategory;
use App\Models\Unit;
use App\Support\AuditMonth;
use App\Support\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class LedgerPostingService
{
    public const AUTO_VOID = 'Auto: booking no longer eligible';

    private const ELIGIBLE = ['confirmed', 'altered'];
    private const RETAINING = ['canceled', 'noshow'];
    private const BOOKING_RULES = ['flat_per_booking', 'flat_per_night', 'percent_of_revenue'];
    private const CHECKOUT_HANDOVER_SLUGS = ['cleaning-laundry'];

    private ?Collection $categoryCache = null;

    public function __construct(
        private readonly FinancialRuleResolver $resolver,
        private readonly PeriodLockService $locks,
    ) {}

    /** Used by BookingService: a ledger problem must never block a booking. Retried from the queue. */
    public function syncBookingSafely(Booking $booking): void
    {
        try {
            $this->syncBooking($booking);
        } catch (Throwable $e) {
            report($e);
            SyncBookingLedgerJob::dispatch($booking->getKey())->afterCommit();
        }
    }

    public function syncBooking(Booking $booking): void
    {
        DB::transaction(function () use ($booking): void {
            /** @var Booking|null $b */
            $b = Booking::query()->with('unit')->lockForUpdate()->find($booking->getKey());

            if ($b === null) {
                return;
            }

            $all = LedgerTransaction::query()
                ->where('booking_id', $b->id)
                ->whereNull('parking_slot_id')
                ->whereIn('origin', ['booking', 'rule', 'adjustment'])
                ->get();

            $system = $all->where('origin', '!=', 'adjustment');
            $adjustments = $all->where('origin', 'adjustment')
                ->groupBy(fn (LedgerTransaction $r) => (string) data_get($r->meta, 'adjusts_key'));

            $locked = [];
            $isLocked = function (int $unitId, string $month) use (&$locked): bool {
                return $locked["{$unitId}|{$month}"] ??= $this->locks->isLocked($unitId, $month);
            };

            $desired = $this->desired($b, $system, $adjustments, $isLocked);
            $current = $system->filter(fn (LedgerTransaction $r) => $r->source_key !== null)->keyBy('source_key');

            $caps = [];

            foreach ($desired as $key => $spec) {
                $row = $current->get($key);

                if ($isLocked((int) $spec['unit_id'], $spec['audit_month'])) {
                    $this->adjustLocked($b, $key, $spec, $row, $adjustments->get($key, collect()));

                    continue;
                }

                $this->trackCap($caps, (int) $spec['unit_id'], $spec['audit_month'], (int) $spec['category_id'], $spec['meta']);
                $this->upsert($key, $spec, $row);
            }

            foreach ($current as $key => $row) {
                if (isset($desired[$key]) || $row->voided_at !== null) {
                    continue;
                }

                $month = $row->audit_month->toDateString();

                if ($isLocked((int) $row->unit_id, $month)) {
                    $this->adjustLocked($b, $key, null, $row, $adjustments->get($key, collect()));

                    continue;
                }

                $this->trackCap($caps, (int) $row->unit_id, $month, (int) $row->category_id, $row->meta);
                $row->forceFill(['voided_at' => now(), 'void_reason' => self::AUTO_VOID])->save();
            }

            foreach ($caps as [$unitId, $month, $categoryId]) {
                $this->refreshCap($unitId, $month, $categoryId);
            }
        });
    }

    private function isManualSource(string $otaSource): bool
    {
        return in_array($otaSource, config('beds24.manual_ota_sources', ['direct']), true);
    }

    /**
     * Posts the flat_monthly rules (internet, Netflix, fixed association dues…) for every active unit.
     * Idempotent: existing rows are never rewritten. Locked unit-months are skipped.
     *
     * @return array{units_processed: int, created: int, skipped_existing: int, skipped_locked: int}
     */
    public function generateMonthly(string $auditMonth, ?int $unitId = null): array
    {
        $result = ['units_processed' => 0, 'created' => 0, 'skipped_existing' => 0, 'skipped_locked' => 0];
        $tz = config('katrium.timezone');
        $monthEnd = Carbon::parse($auditMonth)->endOfMonth()->toDateString();
        $cutoff = Carbon::parse($auditMonth, $tz)->addMonthNoOverflow()->startOfMonth()->utc();

        Unit::query()
            ->where('is_active', true)
            ->where('created_at', '<', $cutoff)
            ->when($unitId, fn ($q) => $q->whereKey($unitId))
            ->orderBy('id')
            ->chunkById(100, function ($units) use (&$result, $auditMonth, $monthEnd): void {
                foreach ($units as $unit) {
                    $result['units_processed']++;

                    if ($this->locks->isLocked($unit->id, $auditMonth)) {
                        $result['skipped_locked']++;

                        continue;
                    }

                    DB::transaction(function () use ($unit, $auditMonth, $monthEnd, &$result): void {
                        $this->generateForUnit($unit, $auditMonth, $monthEnd, $result);
                    });

                    gc_collect_cycles();
                }

                gc_collect_cycles();
            });

        return $result;
    }

    public function refreshCap(int $unitId, string $month, int $categoryId): void
    {
        if ($this->locks->isLocked($unitId, $month)) {
            return;
        }

        $unit = Unit::query()->find($unitId);
        $category = $this->categories()->firstWhere('id', $categoryId);

        if ($unit === null || $category === null) {
            return;
        }

        $key = sprintf('cap:%d:%d:%s', $unitId, $categoryId, substr($month, 0, 7));
        $row = LedgerTransaction::query()->where('source_key', $key)->lockForUpdate()->first();

        if ($row?->is_overridden) {
            return;
        }

        $winner = $this->resolver->forUnit($unit)->firstWhere('category_id', $categoryId);
        $cap = ($winner && $winner->is_active && $winner->rule_type === 'flat_per_night' && $winner->monthly_cap !== null)
            ? Money::cents($winner->monthly_cap)
            : null;

        $total = Money::cents((string) LedgerTransaction::query()->active()
            ->where('unit_id', $unitId)
            ->where('audit_month', $month)
            ->where('category_id', $categoryId)
            ->where('origin', 'rule')
            ->where('source_key', 'like', 'bk:%')
            ->sum('amount'));

        $excess = $cap === null ? 0 : max(0, $total - $cap);

        if ($excess === 0) {
            if ($row && $row->voided_at === null) {
                $row->forceFill(['voided_at' => now(), 'void_reason' => 'Auto: monthly cap no longer exceeded'])->save();
            }

            return;
        }

        $values = [
            'unit_amount' => Money::format(-$excess),
            'quantity' => '1.00',
            'amount' => Money::format(-$excess),
            'voided_at' => null,
            'void_reason' => null,
            'meta' => ['rule_type' => 'flat_per_night_cap', 'monthly_cap' => Money::format($cap)],
        ];

        if ($row) {
            $row->fill($values)->save();

            return;
        }

        LedgerTransaction::query()->create($values + [
            'unit_id' => $unitId,
            'category_id' => $categoryId,
            'type' => $category->type,
            'treatment' => $category->treatment,
            'origin' => 'rule',
            'source_key' => $key,
            'description' => 'Monthly cap applied',
            'transaction_date' => Carbon::parse($month)->endOfMonth()->toDateString(),
            'audit_month' => $month,
        ]);
    }

    // ---------------------------------------------------------------------
    // What a booking should have posted (Option A: night-of-stay bucketing)
    // ---------------------------------------------------------------------

    /**
     * @param  callable(int, string): bool  $isLocked
     * @return array<string, array<string, mixed>> keyed by source_key
     */
    private function desired(Booking $b, Collection $existing, Collection $adjustments, callable $isLocked): array
    {
        if ($b->ota_source === 'block') {
            return [];
        }

        $specs = [];
        $keyedExisting = $existing->filter(fn (LedgerTransaction $r) => $r->source_key !== null)->keyBy('source_key');

        $effectiveAmount = function (LedgerTransaction $row) use ($adjustments): int {
            $base = $row->voided_at === null ? Money::cents($row->amount) : 0;
            $applied = $adjustments->get((string) $row->source_key, collect())
                ->whereNull('voided_at')
                ->sum(fn (LedgerTransaction $a) => Money::cents($a->amount));

            return $base + (int) $applied;
        };

        $isStaffVoided = fn (?LedgerTransaction $row): bool => $row !== null && $row->voided_at !== null && ! $this->isAutoVoid($row);

        if (in_array($b->status, self::ELIGIBLE, true)) {
            $price = Money::cents($b->total_price);
            $petFee = $this->petFeeCents($b, $price);
            $room = $price - $petFee;

            $buckets = $this->bucketNights($b);
            $months = array_keys($buckets);
            $mFirst = $months[0];
            $mLast = $months[count($months) - 1];
            $totalNights = array_sum(array_column($buckets, 'nights'));
            $isMultiMonth = count($months) > 1;
            $spanLabel = $this->staySpanLabel($b);

            $openMonths = array_values(array_filter($months, fn (string $m) => ! $isLocked((int) $b->unit_id, $m)));
            $rolloverMeta = fn (string $m): array => $isMultiMonth ? [
                'is_rollover' => true,
                'nights_in_month' => $buckets[$m]['nights'],
                'total_nights' => $totalNights,
                'stay_span' => $spanLabel,
            ] : [];

            $baseRoomMeta = [
                // Net is posted as income. These keep what Beds24 sent so we can compare while testing.
                'price' => Money::toFloat($price),
                'room_total' => Money::toFloat($room),
                'pet_fee' => Money::toFloat($petFee),
                'commission' => Money::toFloat(Money::cents($b->commission_amount)),
                'price_plus_commission' => Money::toFloat($price + Money::cents($b->commission_amount)),
                'beds24_booking_id' => $b->beds24_booking_id,
                'beds24_modified_time' => data_get($b->channel_data, 'beds24_modified_time'),
            ];

            // --- 1. Room revenue (Option A + locked-month residual) ---
            $income = $this->category('room-rate');
            $roomExisting = $existing
                ->where('category_id', $income->id)
                ->where('origin', 'booking')
                ->filter(fn (LedgerTransaction $r) => $r->source_key !== null);

            $lockedRoomRows = $roomExisting
                ->filter(fn (LedgerTransaction $r) => $isLocked((int) $r->unit_id, $r->audit_month->toDateString()))
                ->sortBy(fn (LedgerTransaction $r) => $r->audit_month->toDateString())
                ->values();

            $lockedRoomSum = 0;
            $roomByMonth = [];
            $lockedRoomKeys = [];

            foreach ($lockedRoomRows as $lr) {
                $eff = $effectiveAmount($lr);
                $lrMonth = $lr->audit_month->toDateString();
                $lockedRoomSum += $eff;
                $roomByMonth[$lrMonth] = ($roomByMonth[$lrMonth] ?? 0) + $eff;
                $lockedRoomKeys[] = $lr->source_key;

                $specs[$lr->source_key] = $this->makeSpec(
                    $b, $income, $lrMonth, $lr->transaction_date->toDateString(),
                    $eff, 100, $eff, 'booking', $lr->meta ?? [], true,
                    $lr->description, (int) $lr->unit_id,
                );
            }

            $openResidual = $room - $lockedRoomSum;

            if ($lockedRoomRows->isEmpty() && $openMonths === []) {
                // Brand-new booking inside already-locked month(s): split across stay months for adjustments.
                foreach ($this->allocateByNights($room, $buckets, $months) as $m => $mCents) {
                    $roomByMonth[$m] = $mCents;
                    $specs[$this->key($b, $income, $m)] = $this->makeSpec(
                        $b, $income, $m, $buckets[$m]['last_night'],
                        $mCents, 100, $mCents, 'booking',
                        $baseRoomMeta + $rolloverMeta($m) + ['month_room' => Money::toFloat($mCents)],
                        true, $isMultiMonth ? $this->nightRangeLabel($buckets[$m], $totalNights, $spanLabel) : null,
                    );
                }
            } elseif ($openMonths === [] || $openResidual < 0) {
                // All stay months locked, or shortening/refund dipped below already-locked room total.
                $lastKey = $lockedRoomKeys[count($lockedRoomKeys) - 1];
                $target = Money::cents($specs[$lastKey]['amount']) + $openResidual;
                $specs[$lastKey]['unit_amount'] = Money::format($target);
                $specs[$lastKey]['amount'] = Money::format($target);
                $lastLockedMonth = $specs[$lastKey]['audit_month'];
                $roomByMonth[$lastLockedMonth] = ($roomByMonth[$lastLockedMonth] ?? 0) + $openResidual;
            } else {
                foreach ($this->allocateByNights($openResidual, $buckets, $openMonths) as $m => $mCents) {
                    $roomByMonth[$m] = $mCents;
                    $specs[$this->key($b, $income, $m)] = $this->makeSpec(
                        $b, $income, $m, $buckets[$m]['last_night'],
                        $mCents, 100, $mCents, 'booking',
                        $baseRoomMeta + $rolloverMeta($m) + ['month_room' => Money::toFloat($mCents)],
                        true, $isMultiMonth ? $this->nightRangeLabel($buckets[$m], $totalNights, $spanLabel) : null,
                    );
                }
            }

            // --- 2. Pet fee (100% KM / management_only category, posted once in check-in month) ---
            $pet = $this->category('pet-fee');
            $lockedPetRows = $existing
                ->where('category_id', $pet->id)
                ->where('origin', 'booking')
                ->filter(fn (LedgerTransaction $r) => $r->source_key !== null && $r->voided_at === null && $isLocked((int) $r->unit_id, $r->audit_month->toDateString()))
                ->sortBy(fn (LedgerTransaction $r) => $r->audit_month->toDateString())
                ->values();

            if ($lockedPetRows->isNotEmpty()) {
                $petSum = 0;
                $lastPetKey = null;
                foreach ($lockedPetRows as $lp) {
                    $eff = $effectiveAmount($lp);
                    $petSum += $eff;
                    $lastPetKey = $lp->source_key;
                    $specs[$lp->source_key] = $this->makeSpec(
                        $b, $pet, $lp->audit_month->toDateString(), $lp->transaction_date->toDateString(),
                        $eff, 100, $eff, 'booking', $lp->meta ?? [], true,
                        $lp->description, (int) $lp->unit_id,
                    );
                }
                if ($petFee !== $petSum && $lastPetKey !== null) {
                    $target = Money::cents($specs[$lastPetKey]['amount']) + ($petFee - $petSum);
                    $specs[$lastPetKey]['unit_amount'] = Money::format($target);
                    $specs[$lastPetKey]['amount'] = Money::format($target);
                }
            } elseif ($petFee > 0) {
                $petKey = $this->key($b, $pet, $mFirst);
                if (! $isStaffVoided($keyedExisting->get($petKey))) {
                    $specs[$petKey] = $this->makeSpec(
                        $b, $pet, $mFirst, $buckets[$mFirst]['last_night'],
                        $petFee, 100, $petFee, 'booking', [
                            'pets' => (int) $b->num_pets,
                            'pet_fee_type' => collect($b->price_breakdown['lines'] ?? [])->firstWhere('type', 'pet')['pet_fee_type'] ?? null,
                        ] + $rolloverMeta($mFirst),
                        true, $isMultiMonth ? Str::limit("Pet fee · {$spanLabel}", 255, '') : null,
                    );
                }
            }

            // --- 3. Booking rules ---
            $ruleRows = $existing->where('origin', 'rule')->groupBy('category_id');
            $winners = $this->resolver->forUnit($b->unit)->keyBy('category_id');
            $categories = $this->categories()->keyBy('id');

            foreach ($ruleRows->keys()->merge($winners->keys())->unique() as $categoryId) {
                $category = $categories->get($categoryId);
                $catRows = $ruleRows->get($categoryId, collect());
                $latest = $catRows->sortBy('id')->last();
                $rule = $winners->get($categoryId);

                if ($category === null) {
                    continue;
                }

                if ($latest === null && ! $this->ruleApplies($rule, $category)) {
                    continue;
                }

                $frozen = $latest?->meta;
                $type = $frozen['rule_type'] ?? $rule?->rule_type;
                $rate = $frozen['rate'] ?? ($rule?->amount !== null ? (string) $rule->amount : null);
                $percent = $frozen['percent'] ?? ($rule?->percent !== null ? (string) $rule->percent : null);
                $metaBase = [
                    'rule_id' => $frozen['rule_id'] ?? $rule?->id,
                    'rule_type' => $type,
                    'rate' => $rate,
                    'percent' => $percent,
                    'label' => $frozen['label'] ?? $rule?->label,
                ];

                if ($type === 'flat_per_night' && $rate !== null) {
                    $unitCents = Money::cents($rate);

                    foreach ($buckets as $m => $bucket) {
                        $n = $bucket['nights'];
                        if ($n === 0 && $isMultiMonth) {
                            continue;
                        }

                        $key = $this->key($b, $category, $m);
                        if ($isStaffVoided($keyedExisting->get($key))) {
                            continue;
                        }

                        $specs[$key] = $this->makeSpec(
                            $b, $category, $m, $bucket['last_night'],
                            $unitCents, $n * 100, Money::mulQty($unitCents, $n), 'rule',
                            $metaBase + $rolloverMeta($m), false,
                            $isMultiMonth ? $this->nightRangeLabel($bucket, $totalNights, $spanLabel) : null,
                        );
                    }
                } elseif ($type === 'flat_per_booking' && $rate !== null) {
                    $lockedCatRows = $catRows
                        ->filter(fn (LedgerTransaction $r) => $r->source_key !== null && $r->voided_at === null && $isLocked((int) $r->unit_id, $r->audit_month->toDateString()))
                        ->sortBy(fn (LedgerTransaction $r) => $r->audit_month->toDateString())
                        ->values();

                    if ($lockedCatRows->isNotEmpty()) {
                        // Already posted in a locked month (e.g. stay extended past locked check-out): keep pinned, never double-post.
                        foreach ($lockedCatRows as $lr) {
                            $eff = $effectiveAmount($lr);
                            $specs[$lr->source_key] = $this->makeSpec(
                                $b, $category, $lr->audit_month->toDateString(), $lr->transaction_date->toDateString(),
                                $eff, 100, $eff, 'rule', $lr->meta ?? $metaBase, false,
                                $lr->description, (int) $lr->unit_id,
                            );
                        }
                        continue;
                    }

                    $isCheckout = in_array($category->slug, self::CHECKOUT_HANDOVER_SLUGS, true);
                    $targetMonth = $isCheckout ? $mLast : $mFirst;
                    $key = $this->key($b, $category, $targetMonth);

                    if ($isStaffVoided($keyedExisting->get($key))) {
                        continue;
                    }

                    $unitCents = Money::cents($rate);
                    $desc = $isMultiMonth
                        ? Str::limit(($isCheckout ? 'Check-out handover' : 'Stay')." · {$spanLabel}", 255, '')
                        : null;

                    $specs[$key] = $this->makeSpec(
                        $b, $category, $targetMonth, $buckets[$targetMonth]['last_night'],
                        $unitCents, 100, $unitCents, 'rule',
                        $metaBase + $rolloverMeta($targetMonth), false, $desc,
                    );
                } elseif ($type === 'percent_of_revenue' && $percent !== null) {
                    // Based strictly on prorated room revenue per month (pet-fee excluded; tied parking handled separately).
                    $targetTotal = Money::percent($room, $percent);
                    $lockedCatRows = $catRows
                        ->filter(fn (LedgerTransaction $r) => $r->source_key !== null && $isLocked((int) $r->unit_id, $r->audit_month->toDateString()))
                        ->sortBy(fn (LedgerTransaction $r) => $r->audit_month->toDateString())
                        ->values();

                    $lockedSum = 0;
                    $lockedKeys = [];

                    foreach ($lockedCatRows as $lr) {
                        $eff = $effectiveAmount($lr);
                        $lockedSum += $eff;
                        $lockedKeys[] = $lr->source_key;
                        $specs[$lr->source_key] = $this->makeSpec(
                            $b, $category, $lr->audit_month->toDateString(), $lr->transaction_date->toDateString(),
                            $eff, 100, $eff, 'rule', $lr->meta ?? $metaBase, false,
                            $lr->description, (int) $lr->unit_id,
                        );
                    }

                    $residual = $targetTotal - $lockedSum;

                    if ($lockedCatRows->isEmpty() && $openMonths === []) {
                        foreach ($this->allocateByWeights($targetTotal, $roomByMonth, $months) as $m => $mCents) {
                            $key = $this->key($b, $category, $m);
                            if ($isStaffVoided($keyedExisting->get($key))) {
                                continue;
                            }
                            $specs[$key] = $this->makeSpec(
                                $b, $category, $m, $buckets[$m]['last_night'],
                                $mCents, 100, $mCents, 'rule',
                                $metaBase + $rolloverMeta($m), false,
                                $isMultiMonth ? $this->nightRangeLabel($buckets[$m], $totalNights, $spanLabel) : null,
                            );
                        }
                    } elseif ($openMonths === [] || $residual < 0) {
                        $lastKey = $lockedKeys[count($lockedKeys) - 1];
                        $target = Money::cents($specs[$lastKey]['amount']) + $residual;
                        $specs[$lastKey]['unit_amount'] = Money::format($target);
                        $specs[$lastKey]['amount'] = Money::format($target);
                    } else {
                        $openWeights = array_intersect_key($roomByMonth, array_flip($openMonths));
                        foreach ($this->allocateByWeights($residual, $openWeights, $openMonths) as $m => $mCents) {
                            $key = $this->key($b, $category, $m);
                            if ($isStaffVoided($keyedExisting->get($key))) {
                                continue;
                            }
                            $specs[$key] = $this->makeSpec(
                                $b, $category, $m, $buckets[$m]['last_night'],
                                $mCents, 100, $mCents, 'rule',
                                $metaBase + $rolloverMeta($m), false,
                                $isMultiMonth ? $this->nightRangeLabel($buckets[$m], $totalNights, $spanLabel) : null,
                            );
                        }
                    }
                }
            }
        }

        if ($this->isManualSource($b->ota_source) && in_array($b->status, self::RETAINING, true)) {
            $retained = min(Money::cents($b->amount_paid), Money::cents($b->deposit));
            $category = $this->category('forfeited-deposit');
            $prior = $existing->where('category_id', $category->id)->sortBy('id')->last();

            if ($retained > 0 && ! $isStaffVoided($prior)) {
                $tz = config('katrium.timezone');
                $fMonth = $prior ? $prior->audit_month->toDateString() : AuditMonth::current();
                $fDate = $prior ? $prior->transaction_date->toDateString() : now($tz)->toDateString();

                $specs[$this->key($b, $category, $fMonth)] = $this->makeSpec(
                    $b, $category, $fMonth, $fDate, $retained, 100, $retained, 'booking',
                    ['reason' => 'Non-refundable deposit retained on '.$b->status], true,
                );
            }
        }

        return $specs;
    }

    /**
     * Groups stay nights [check_in, check_out) by calendar month using stored wall-clock dates.
     *
     * @return array<string, array{nights: int, first_night: string, last_night: string, start_idx: int, end_idx: int}>
     */
    private function bucketNights(Booking $b): array
    {
        $tz = config('katrium.timezone');
        $inDate = $b->check_in->toDateString();
        $outDate = $b->check_out->toDateString();

        $cursor = Carbon::createFromFormat('Y-m-d', $inDate, $tz)->startOfDay();
        $end = Carbon::createFromFormat('Y-m-d', $outDate, $tz)->startOfDay();

        if ($end->lte($cursor)) {
            $month = $cursor->copy()->startOfMonth()->toDateString();

            return [$month => [
                'nights' => 0,
                'first_night' => $inDate,
                'last_night' => $inDate,
                'start_idx' => 0,
                'end_idx' => 0,
            ]];
        }

        $buckets = [];
        $idx = 0;

        while ($cursor->lt($end)) {
            $idx++;
            $day = $cursor->toDateString();
            $month = $cursor->copy()->startOfMonth()->toDateString();

            if (! isset($buckets[$month])) {
                $buckets[$month] = [
                    'nights' => 1,
                    'first_night' => $day,
                    'last_night' => $day,
                    'start_idx' => $idx,
                    'end_idx' => $idx,
                ];
            } else {
                $buckets[$month]['nights']++;
                $buckets[$month]['last_night'] = $day;
                $buckets[$month]['end_idx'] = $idx;
            }

            $cursor->addDay();
        }

        return $buckets;
    }

    /**
     * Integer-centavo allocation proportional to nights, putting the exact remainder on the last month.
     *
     * @param  array<string, array{nights: int}>  $buckets
     * @param  list<string>  $months
     * @return array<string, int>
     */
    private function allocateByNights(int $totalCents, array $buckets, array $months): array
    {
        $totalNights = array_sum(array_map(fn (string $m) => $buckets[$m]['nights'], $months));
        $lastIdx = count($months) - 1;
        $allocated = 0;
        $result = [];

        foreach ($months as $i => $m) {
            if ($i === $lastIdx) {
                $share = $totalCents - $allocated;
            } elseif ($totalNights > 0) {
                $share = intdiv($totalCents, $totalNights) * $buckets[$m]['nights'];
            } else {
                $share = 0;
            }

            $result[$m] = $share;
            $allocated += $share;
        }

        return $result;
    }

    /**
     * Integer-centavo allocation proportional to month weights (e.g. prorated room revenue), remainder on last month.
     *
     * @param  array<string, int>  $weights
     * @param  list<string>  $months
     * @return array<string, int>
     */
    private function allocateByWeights(int $totalCents, array $weights, array $months): array
    {
        $weightSum = array_sum(array_map(fn (string $m) => max(0, $weights[$m] ?? 0), $months));
        $lastIdx = count($months) - 1;
        $allocated = 0;
        $result = [];

        foreach ($months as $i => $m) {
            if ($i === $lastIdx) {
                $share = $totalCents - $allocated;
            } elseif ($weightSum > 0) {
                $share = intdiv($totalCents * max(0, $weights[$m] ?? 0), $weightSum);
            } else {
                $share = 0;
            }

            $result[$m] = $share;
            $allocated += $share;
        }

        return $result;
    }

    private function staySpanLabel(Booking $b): string
    {
        $in = Carbon::createFromFormat('Y-m-d', $b->check_in->toDateString());
        $out = Carbon::createFromFormat('Y-m-d', $b->check_out->toDateString());

        if ($in->year !== $out->year) {
            return $in->format('M j, Y').'–'.$out->format('M j, Y');
        }

        if ($in->month !== $out->month) {
            return $in->format('M j').'–'.$out->format('M j');
        }

        return $in->format('M j').'–'.$out->format('j');
    }

    /** @param array{nights: int, start_idx: int, end_idx: int} $bucket */
    private function nightRangeLabel(array $bucket, int $totalNights, string $spanLabel): string
    {
        $prefix = $bucket['start_idx'] === $bucket['end_idx']
            ? "Night {$bucket['start_idx']} of {$totalNights}"
            : "Nights {$bucket['start_idx']}–{$bucket['end_idx']} of {$totalNights}";

        return Str::limit("{$prefix} · {$spanLabel}", 255, '');
    }

    /** The pet portion of a direct booking's total, from its stored quote (never more than the total). */
    private function petFeeCents(Booking $b, int $price): int
    {
        if (! $this->isManualSource($b->ota_source) || ! is_array($b->price_breakdown)) {
            return 0;
        }

        $line = collect($b->price_breakdown['lines'] ?? [])->firstWhere('type', 'pet');

        return $line === null ? 0 : min($price, Money::cents($line['amount']));
    }

    private function ruleApplies(?FinancialRule $rule, TransactionCategory $category): bool
    {
        return $rule !== null
            && $rule->is_active
            && $category->is_active
            && in_array($rule->rule_type, self::BOOKING_RULES, true);
    }

    // ---------------------------------------------------------------------
    // Reconcile
    // ---------------------------------------------------------------------

    private function upsert(string $key, array $spec, ?LedgerTransaction $row): void
    {
        $payload = $this->payload($spec, $key);

        if ($row === null) {
            LedgerTransaction::query()->create($payload);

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

        $row->fill(Arr::only($payload, [
            'description', 'unit_amount', 'quantity', 'amount', 'transaction_date', 'channel', 'meta',
        ]))->save();
    }

    /** A row that belongs to an approved month is never touched: post the difference as an adjustment. */
    private function adjustLocked(Booking $b, string $key, ?array $spec, ?LedgerTransaction $row, Collection $adjustments): void
    {
        $desired = $spec ? Money::cents($spec['amount']) : 0;
        $base = ($row && $row->voided_at === null) ? Money::cents($row->amount) : 0;
        $applied = $adjustments->whereNull('voided_at')->sum(fn (LedgerTransaction $a) => Money::cents($a->amount));
        $delta = $desired - ($base + $applied);

        if ($delta === 0) {
            return;
        }

        $unitId = (int) ($spec['unit_id'] ?? $row->unit_id);
        $categoryId = (int) ($spec['category_id'] ?? $row->category_id);
        $month = $spec['audit_month'] ?? $row->audit_month->toDateString();
        $category = $this->categories()->firstWhere('id', $categoryId);

        LedgerTransaction::query()->create([
            'unit_id' => $unitId,
            'booking_id' => $b->id,
            'category_id' => $categoryId,
            'type' => $category->type,
            'treatment' => $row?->treatment ?? $category->treatment,
            'origin' => 'adjustment',
            'source_key' => 'adj:'.$key.':'.($adjustments->count() + 1),
            'description' => sprintf('Adjustment: booking #%d changed after %s was approved', $b->id, Carbon::parse($month)->format('F Y')),
            'unit_amount' => Money::format($delta),
            'quantity' => '1.00',
            'amount' => Money::format($delta),
            'transaction_date' => now(config('katrium.timezone'))->toDateString(),
            'audit_month' => $this->locks->earliestOpenAfter($unitId, $month),
            'adjusts_audit_month' => $month,
            'channel' => $spec['channel'] ?? $row?->channel,
            'meta' => ['adjusts_key' => $key],
        ]);
    }

    private function generateForUnit(Unit $unit, string $month, string $monthEnd, array &$result): void
    {
        $rules = $this->resolver->activeForUnit($unit)
            ->filter(fn (FinancialRule $r) => in_array($r->rule_type, ['flat_monthly', 'flat_per_night'], true));

        $keys = $rules->mapWithKeys(fn (FinancialRule $r) => [$this->monthlyKey($unit->id, $r->category_id, $month) => $r]);
        $existing = LedgerTransaction::query()->whereIn('source_key', $keys->keys())->pluck('source_key')->flip();

        foreach ($rules as $rule) {
            $category = $rule->category;

            if ($rule->rule_type === 'flat_per_night') {
                if ($rule->monthly_cap !== null) {
                    $this->refreshCap($unit->id, $month, $category->id);
                }

                continue;
            }

            // Settlement lines are for owners; KM-owned units have none.
            if ($category->treatment === 'owner_settlement' && $unit->partner_id === null) {
                continue;
            }

            $key = $this->monthlyKey($unit->id, $category->id, $month);

            if ($existing->has($key)) {
                $result['skipped_existing']++;

                continue;
            }

            $cents = Money::cents($rule->amount);

            LedgerTransaction::query()->create([
                'unit_id' => $unit->id,
                'category_id' => $category->id,
                'type' => $category->type,
                'treatment' => $category->treatment,
                'origin' => 'rule',
                'source_key' => $key,
                'unit_amount' => Money::format($cents),
                'quantity' => '1.00',
                'amount' => Money::format($cents),
                'transaction_date' => $monthEnd,
                'audit_month' => $month,
                'meta' => ['rule_id' => $rule->id, 'rule_type' => 'flat_monthly', 'rate' => Money::format($cents), 'label' => $rule->label],
            ]);

            $result['created']++;
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function makeSpec(
        Booking $b,
        TransactionCategory $c,
        string $month,
        string $date,
        int $unitCents,
        int $qtyHundredths,
        int $amountCents,
        string $origin,
        array $meta,
        bool $withChannel = false,
        ?string $description = null,
        ?int $unitId = null,
    ): array {
        return [
            'booking_id' => $b->id,
            'unit_id' => $unitId ?? $b->unit_id,
            'category_id' => $c->id,
            'type' => $c->type,
            'treatment' => $c->treatment,
            'origin' => $origin,
            'description' => $description,
            'unit_amount' => Money::format($unitCents),
            'quantity' => Money::format($qtyHundredths),
            'amount' => Money::format($amountCents),
            'transaction_date' => $date,
            'audit_month' => $month,
            'channel' => $withChannel ? $b->ota_source : null,
            'meta' => $meta,
        ];
    }

    private function payload(array $spec, string $key): array
    {
        return Arr::only($spec, [
            'unit_id', 'booking_id', 'category_id', 'type', 'treatment', 'origin', 'description', 'unit_amount',
            'quantity', 'amount', 'transaction_date', 'audit_month', 'channel', 'meta',
        ]) + ['source_key' => $key];
    }

    private function trackCap(array &$caps, int $unitId, string $month, int $categoryId, ?array $meta): void
    {
        if (data_get($meta, 'rule_type') === 'flat_per_night') {
            $caps["{$unitId}|{$month}|{$categoryId}"] = [$unitId, $month, $categoryId];
        }
    }

    private function key(Booking $b, TransactionCategory $c, string $month): string
    {
        return sprintf('bk:%d:%d:%d:%s', $b->id, $b->unit_id, $c->id, substr($month, 0, 7));
    }

    private function monthlyKey(int $unitId, int $categoryId, string $month): string
    {
        return sprintf('mo:%d:%d:%s', $unitId, $categoryId, substr($month, 0, 7));
    }

    private function isAutoVoid(LedgerTransaction $row): bool
    {
        return str_starts_with((string) $row->void_reason, 'Auto:');
    }

    private function categories(): Collection
    {
        return $this->categoryCache ??= TransactionCategory::query()->get();
    }

    private function category(string $slug): TransactionCategory
    {
        return $this->categories()->firstWhere('slug', $slug)
            ?? throw new \RuntimeException("Transaction category '{$slug}' is missing. Run TransactionCategoriesSeeder.");
    }
}