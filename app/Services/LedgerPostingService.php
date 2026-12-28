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
use Throwable;

class LedgerPostingService
{
    public const AUTO_VOID = 'Auto: booking no longer eligible';

    private const ELIGIBLE = ['confirmed', 'altered'];
    private const RETAINING = ['canceled', 'noshow'];
    private const BOOKING_RULES = ['flat_per_booking', 'flat_per_night', 'percent_of_revenue'];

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
                ->whereIn('origin', ['booking', 'rule', 'adjustment'])
                ->get();

            $system = $all->where('origin', '!=', 'adjustment');
            $adjustments = $all->where('origin', 'adjustment')
                ->groupBy(fn (LedgerTransaction $r) => (string) data_get($r->meta, 'adjusts_key'));

            $desired = $this->desired($b, $system);
            $current = $system->keyBy('source_key');

            $caps = [];
            $locked = [];
            $isLocked = function (int $unitId, string $month) use (&$locked): bool {
                return $locked["{$unitId}|{$month}"] ??= $this->locks->isLocked($unitId, $month);
            };

            foreach ($desired as $key => $spec) {
                $row = $current->get($key);

                if ($isLocked($spec['unit_id'], $spec['audit_month'])) {
                    $this->adjustLocked($b, $key, $spec, $row, $adjustments->get($key, collect()));

                    continue;
                }

                $this->trackCap($caps, $spec['unit_id'], $spec['audit_month'], $spec['category_id'], $spec['meta']);
                $this->upsert($key, $spec, $row);
            }

            foreach ($current as $key => $row) {
                if (isset($desired[$key]) || $row->voided_at !== null) {
                    continue;
                }

                $month = $row->audit_month->toDateString();

                if ($isLocked($row->unit_id, $month)) {
                    $this->adjustLocked($b, $key, null, $row, $adjustments->get($key, collect()));

                    continue;
                }

                $this->trackCap($caps, $row->unit_id, $month, $row->category_id, $row->meta);
                $row->forceFill(['voided_at' => now(), 'void_reason' => self::AUTO_VOID])->save();
            }

            foreach ($caps as [$unitId, $month, $categoryId]) {
                $this->refreshCap($unitId, $month, $categoryId);
            }
        });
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
    // What a booking should have posted
    // ---------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> keyed by source_key */
    private function desired(Booking $b, Collection $existing): array
    {
        if ($b->ota_source === 'block') {
            return [];
        }

        $month = $b->audit_month->toDateString();
        $specs = [];

        if (in_array($b->status, self::ELIGIBLE, true)) {
            $price = Money::cents($b->total_price);
            $nights = $this->nights($b);
            $date = $b->check_out->toDateString();

            // A direct booking's quoted pet fee is carved out of the total and posted as its own income line.
            $petFee = $this->petFeeCents($b, $price);
            $room = $price - $petFee;

            $income = $this->category('room-rate');
            $specs[$this->key($b, $income, $month)] = $this->makeSpec($b, $income, $month, $date, $room, 100, $room, 'booking', [
                // Net is posted as income. These keep what Beds24 sent so we can compare while testing.
                'pet_fee' => Money::toFloat($petFee),
                'price' => Money::toFloat($price),
                'commission' => Money::toFloat(Money::cents($b->commission_amount)),
                'price_plus_commission' => Money::toFloat($price + Money::cents($b->commission_amount)),
                'beds24_booking_id' => $b->beds24_booking_id,
                'beds24_modified_time' => data_get($b->channel_data, 'beds24_modified_time'),
            ], true);

            if ($petFee > 0) {
                $pet = $this->category('pet-fee');
                $specs[$this->key($b, $pet, $month)] = $this->makeSpec($b, $pet, $month, $date, $petFee, 100, $petFee, 'booking', [
                    'pets' => (int) $b->num_pets,
                    'pet_fee_type' => collect($b->price_breakdown['lines'] ?? [])->firstWhere('type', 'pet')['pet_fee_type'] ?? null,
                ], true);
            }

            $ruleRows = $existing->where('origin', 'rule')->groupBy('category_id');
            $winners = $this->resolver->forUnit($b->unit)->keyBy('category_id');
            $categories = $this->categories()->keyBy('id');

            foreach ($ruleRows->keys()->merge($winners->keys())->unique() as $categoryId) {
                $category = $categories->get($categoryId);
                $latest = $ruleRows->get($categoryId)?->sortBy('id')->last();
                $rule = $winners->get($categoryId);

                if ($category === null || ($latest?->voided_at !== null && ! $this->isAutoVoid($latest))) {
                    continue; // staff removed this line: keep it removed
                }

                if ($latest === null && ! $this->ruleApplies($rule, $category)) {
                    continue;
                }

                $frozen = $latest?->meta;
                $type = $frozen['rule_type'] ?? $rule->rule_type;
                $rate = $frozen['rate'] ?? ($rule?->amount !== null ? (string) $rule->amount : null);
                $percent = $frozen['percent'] ?? ($rule?->percent !== null ? (string) $rule->percent : null);

                [$unitCents, $qty, $amount] = match ($type) {
                    'flat_per_booking' => [Money::cents($rate), 100, Money::cents($rate)],
                    'flat_per_night' => [Money::cents($rate), $nights * 100, Money::mulQty(Money::cents($rate), $nights)],
                    'percent_of_revenue' => [Money::percent($price, $percent), 100, Money::percent($price, $percent)],
                    default => [null, null, null],
                };

                if ($unitCents === null) {
                    continue;
                }

                $specs[$this->key($b, $category, $month)] = $this->makeSpec($b, $category, $month, $date, $unitCents, $qty, $amount, 'rule', [
                    'rule_id' => $frozen['rule_id'] ?? $rule?->id,
                    'rule_type' => $type,
                    'rate' => $rate,
                    'percent' => $percent,
                    'label' => $frozen['label'] ?? $rule?->label,
                ]);
            }
        }

        if ($b->ota_source === 'direct' && in_array($b->status, self::RETAINING, true)) {
            $retained = min(Money::cents($b->amount_paid), Money::cents($b->deposit));
            $category = $this->category('forfeited-deposit');
            $prior = $existing->where('category_id', $category->id)->sortBy('id')->last();

            if ($retained > 0 && ! ($prior?->voided_at !== null && ! $this->isAutoVoid($prior))) {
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

    /** The pet portion of a direct booking's total, from its stored quote (never more than the total). */
    private function petFeeCents(Booking $b, int $price): int
    {
        if ($b->ota_source !== 'direct' || ! is_array($b->price_breakdown)) {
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

        $row->fill(Arr::only($payload, ['unit_amount', 'quantity', 'amount', 'transaction_date', 'channel', 'meta']))->save();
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

        $unitId = $spec['unit_id'] ?? $row->unit_id;
        $categoryId = $spec['category_id'] ?? $row->category_id;
        $month = $spec['audit_month'] ?? $row->audit_month->toDateString();
        $category = $this->categories()->firstWhere('id', $categoryId);

        LedgerTransaction::query()->create([
            'unit_id' => $unitId,
            'booking_id' => $b->id,
            'category_id' => $categoryId,
            'type' => $category->type,
            'treatment' => $category->treatment,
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
        Booking $b, TransactionCategory $c, string $month, string $date,
        int $unitCents, int $qtyHundredths, int $amountCents, string $origin, array $meta, bool $withChannel = false,
    ): array {
        return [
            'booking_id' => $b->id,
            'unit_id' => $b->unit_id,
            'category_id' => $c->id,
            'type' => $c->type,
            'treatment' => $c->treatment,
            'origin' => $origin,
            'description' => null,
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

    private function nights(Booking $b): int
    {
        return (int) round(abs($b->check_in->copy()->startOfDay()->diffInDays($b->check_out->copy()->startOfDay())));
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