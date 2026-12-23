<?php

namespace Database\Seeders;

use App\Models\Booking;
use App\Models\FinancialRule;
use App\Models\Guest;
use App\Models\LedgerTransaction;
use App\Models\Property;
use App\Models\TransactionCategory;
use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Clean, idempotent historical seeder for Barbados 1105A - Sweet Monochrome Retreat.
 *
 * Conventions matched to LedgerPostingService + FinancialSummaryService:
 * - audit_month follows Option B (check-out month) for booking-linked rows.
 * - source_key matches LedgerPostingService (bk:{b}:{u}:{c}:{YYYY-MM} / mo:{u}:{c}:{YYYY-MM}).
 * - Frozen rule meta (rule_id, rule_type, rate, percent, label) preserves historical
 *   rates (notably Prorated Assoc Dues: PHP 187.00/night Apr-Sep, PHP 180.61/night Oct+).
 * - Unit-scoped FinancialRule overrides isolate 1105A rates from Barbados 1004A.
 */
class Barbados1105ASeeder extends Seeder
{
    // ---- VERIFIED AGAINST CURRENT DB ----
    private const PROPERTY_CODE = 'AZNH';
    private const UNIT_NUMBER = '1105A';
    private const UNIT_CODE = 'EN-AZNH-1105A';         // avoids colliding with 1004A's 'EN-AZNH'
    private const OWNER_CODE = 'EN';                     // change if a different Partner owns 1105A
    private const CAT_MISC = 'misc';                     // id 13 (expense, operating)
    private const CAT_OWNER_HOA = 'association-dues-owner'; // id 14 (expense, owner_settlement)
    private const PARTNER_ID = 2;                        // Evie Nielsen (Partner role); change if separate owner
    // -------------------------------------

    private const SEED_PREFIX = 'barb1105a';
    private const CLOSED_MONTHS = [
        '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01',
        '2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01',
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $property = Property::query()
                ->where('code', self::PROPERTY_CODE)
                ->firstOrFail();

            $unit = Unit::query()->updateOrCreate(
                [
                    'property_id' => $property->id,
                    'unit_number' => self::UNIT_NUMBER,
                ],
                [
                    'name' => 'Barbados 1105A - Sweet Monochrome Retreat',
                    'unit_number' => self::UNIT_NUMBER,
                    'code' => self::UNIT_CODE,
                    'owner_code' => self::OWNER_CODE,
                    'partner_id' => self::PARTNER_ID,
                    'partner_share_percent' => 70.00,
                    'qty' => 1,
                    'capacity' => 4, // adjust if 1105A has a different max occupancy
                    'is_active' => true,
                ],
            );

            $categories = TransactionCategory::query()->get()->keyBy('slug');
            foreach ([
                'room-rate', 'cleaning-laundry', 'ads-share', 'guest-treats',
                'internet', 'electric', 'water', 'prorated-assoc-dues', 'netflix',
                self::CAT_MISC, self::CAT_OWNER_HOA,
            ] as $slug) {
                if (! $categories->has($slug)) {
                    throw new \RuntimeException("Missing transaction category slug '{$slug}'.");
                }
            }

            $this->seedUnitFinancialRules($unit, $categories->all());

            $guestCache = [];

            foreach ($this->bookingsData() as $idx => $row) {
                $ci = Carbon::parse($row['check_in']);
                $co = Carbon::parse($row['check_out']);
                $nights = (int) round(abs($ci->copy()->startOfDay()->diffInDays($co->copy()->startOfDay())));
                $auditMonth = $co->copy()->startOfMonth()->toDateString(); // Option B: check-out month

                $guestId = $this->resolveGuestId($row['contact'], $guestCache);

                $booking = Booking::query()->updateOrCreate(
                    [
                        'unit_id' => $unit->id,
                        'check_in' => $ci->format('Y-m-d H:i:s'),
                        'check_out' => $co->format('Y-m-d H:i:s'),
                        'status' => $row['status'],
                        'ota_source' => $row['ota'],
                    ],
                    [
                        'guest_id' => $guestId,
                        'num_adults' => 2,
                        'num_children' => 0,
                        'total_price' => $row['amount'],
                        'amount_paid' => $row['status'] === 'confirmed' ? $row['amount'] : 0.00,
                        'deposit' => $row['deposit'] ?? 0.00,
                        'commission_amount' => 0.00,
                        'sync_status' => 'synced',
                        'notes' => $row['notes'] ?? null,
                    ],
                );

                if ($row['status'] !== 'confirmed' || $row['amount'] <= 0) {
                    continue;
                }

                $txDate = $co->toDateString();
                $ref = sprintf('%s:bk:%03d', self::SEED_PREFIX, $idx + 1);

                // 1. Gross rental income (origin = booking)
                $this->upsertLedgerRow($unit, $booking, $categories['room-rate'], [
                    'seed_ref' => "{$ref}:room",
                    'origin' => 'booking',
                    'description' => $row['contact'].($row['notes'] ? ' | '.Str::limit($row['notes'], 120, '') : ''),
                    'unit_amount' => $row['amount'],
                    'quantity' => 1,
                    'transaction_date' => $txDate,
                    'audit_month' => $auditMonth,
                    'channel' => $row['ota'],
                    'meta' => array_filter([
                        'source_inferred' => $row['source_inferred'] ?? null,
                        'csv_audit_month' => $row['csv_am'],
                    ]),
                ]);

                // 2. Per-booking unit rules (frozen historical rates)
                $duesRate = $auditMonth < '2026-10-01' ? 187.00 : 180.61;

                foreach ([
                    ['cleaning-laundry', 700.00, 1, 'Cleaning & Laundry'],
                    ['ads-share', 100.00, 1, 'Ads Share'],
                    ['guest-treats', 200.00, 1, 'Guest Treats & Amenities'],
                    ['prorated-assoc-dues', $duesRate, $nights, "Prorated Assoc Dues ({$nights}n @ {$duesRate})"],
                ] as [$slug, $rate, $qty, $desc]) {
                    $this->upsertLedgerRow($unit, $booking, $categories[$slug], [
                        'seed_ref' => "{$ref}:{$slug}",
                        'origin' => 'rule',
                        'description' => $desc,
                        'unit_amount' => $rate,
                        'quantity' => $qty,
                        'transaction_date' => $txDate,
                        'audit_month' => $auditMonth,
                        'channel' => null,
                    ]);
                }
            }

            // 3. Monthly fixed rules (Apr-Nov 2026)
            foreach (self::CLOSED_MONTHS as $month) {
                $monthEnd = Carbon::parse($month)->endOfMonth()->toDateString();
                $ym = substr($month, 0, 7);

                $this->upsertLedgerRow($unit, null, $categories['internet'], [
                    'seed_ref' => sprintf('%s:mo:%s:internet', self::SEED_PREFIX, $ym),
                    'origin' => 'rule',
                    'description' => 'Internet Fee (Globe)',
                    'unit_amount' => 749.00,
                    'quantity' => 1,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $month,
                    'channel' => null,
                ]);

                $this->upsertLedgerRow($unit, null, $categories['netflix'], [
                    'seed_ref' => sprintf('%s:mo:%s:netflix', self::SEED_PREFIX, $ym),
                    'origin' => 'rule',
                    'description' => 'Netflix',
                    'unit_amount' => 200.00,
                    'quantity' => 1,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $month,
                    'channel' => null,
                ]);
            }

            // 4. Monthly utilities (manual; includes 0.00 rows for Apr water & Oct electric)
            foreach ($this->utilitiesData() as $month => [$electric, $water, $elecNote]) {
                $monthEnd = Carbon::parse($month)->endOfMonth()->toDateString();
                $ym = substr($month, 0, 7);

                $this->upsertLedgerRow($unit, null, $categories['electric'], [
                    'seed_ref' => sprintf('%s:util:%s:electric', self::SEED_PREFIX, $ym),
                    'origin' => 'manual',
                    'description' => $elecNote ?? 'Electric Fee (SFELAPCO)',
                    'unit_amount' => $electric,
                    'quantity' => 1,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $month,
                    'channel' => null,
                ]);

                $this->upsertLedgerRow($unit, null, $categories['water'], [
                    'seed_ref' => sprintf('%s:util:%s:water', self::SEED_PREFIX, $ym),
                    'origin' => 'manual',
                    'description' => 'Water Bill',
                    'unit_amount' => $water,
                    'quantity' => 1,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $month,
                    'channel' => null,
                ]);
            }

            // 5. Manual miscellaneous items (29 items; Netflix already posted above as rule)
            foreach ($this->miscExpensesData() as $idx => [$month, $desc, $amount]) {
                $monthEnd = Carbon::parse($month)->endOfMonth()->toDateString();
                $ym = substr($month, 0, 7);

                $this->upsertLedgerRow($unit, null, $categories[self::CAT_MISC], [
                    'seed_ref' => sprintf('%s:misc:%s:%02d', self::SEED_PREFIX, $ym, $idx + 1),
                    'origin' => 'manual',
                    'description' => $desc,
                    'unit_amount' => $amount,
                    'quantity' => 1,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $month,
                    'channel' => null,
                ]);
            }

            // 6. Owner settlement (positive amount; FinancialSummaryService subtracts debit expenses)
            $this->upsertLedgerRow($unit, null, $categories[self::CAT_OWNER_HOA], [
                'seed_ref' => self::SEED_PREFIX.':settle:2026-11:hoa',
                'origin' => 'manual',
                'description' => 'Association dues paid for the owner (Nov 2026 PDF)',
                'unit_amount' => 5607.40,
                'quantity' => 1,
                'transaction_date' => '2026-11-30',
                'audit_month' => '2026-11-01',
                'channel' => null,
            ]);
        });
    }

    /**
     * Unit-scoped overrides so 1105A never inherits 1004A / property rates.
     *
     * @param array<string, TransactionCategory> $categories
     */
    private function seedUnitFinancialRules(Unit $unit, array $categories): void
    {
        $rules = [
            ['cleaning-laundry', 'flat_per_booking', 700.00, 'Cleaning & Laundry (1105A)'],
            ['ads-share', 'flat_per_booking', 100.00, 'Ads Share'],
            ['guest-treats', 'flat_per_booking', 200.00, 'Guest Treats & Amenities (1105A)'],
            ['prorated-assoc-dues', 'flat_per_night', 180.61, 'Prorated Assoc Dues (1105A)'],
            ['internet', 'flat_monthly', 749.00, 'Internet Fee (Globe)'],
            ['netflix', 'flat_monthly', 200.00, 'Netflix'],
        ];

        foreach ($rules as [$slug, $type, $amount, $label]) {
            FinancialRule::query()->updateOrCreate(
                [
                    'scope' => 'unit',
                    'unit_id' => $unit->id,
                    'property_id' => null,
                    'category_id' => $categories[$slug]->id,
                ],
                [
                    'rule_type' => $type,
                    'amount' => $amount,
                    'percent' => null,
                    'monthly_cap' => null,
                    'label' => $label,
                    'is_active' => true,
                ],
            );
        }
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function upsertLedgerRow(Unit $unit, ?Booking $booking, TransactionCategory $category, array $attrs): void
    {
        $qty = (float) $attrs['quantity'];
        $unitAmount = (float) $attrs['unit_amount'];

        // Booking-linked automated rows always inherit $booking->audit_month (Option B).
        $auditMonth = ($booking !== null && in_array($attrs['origin'], ['booking', 'rule'], true) && $booking->audit_month !== null)
            ? $booking->audit_month
            : $attrs['audit_month'];

        $ym = $auditMonth instanceof \DateTimeInterface
            ? $auditMonth->format('Y-m')
            : substr((string) $auditMonth, 0, 7);

        $sourceKey = $attrs['source_key'] ?? match (true) {
            in_array($attrs['origin'], ['booking', 'rule'], true) && $booking !== null
                => sprintf('bk:%d:%d:%d:%s', $booking->id, $unit->id, $category->id, $ym),
            $attrs['origin'] === 'rule' && $booking === null
                => sprintf('mo:%d:%d:%s', $unit->id, $category->id, $ym),
            default => null,
        };

        $ruleMeta = [];
        if ($attrs['origin'] === 'rule') {
            $rule = $this->resolveRuleForSeed($unit, $category->id);
            if ($rule !== null) {
                $rate = number_format($unitAmount, 2, '.', '');
                $ruleMeta = $booking !== null
                    ? [
                        'rule_id' => $rule->id,
                        'rule_type' => $rule->rule_type,
                        'rate' => $rule->rule_type === 'percent_of_revenue' ? null : $rate,
                        'percent' => $rule->percent !== null ? (string) $rule->percent : null,
                        'label' => $rule->label,
                    ]
                    : [
                        'rule_id' => $rule->id,
                        'rule_type' => $rule->rule_type,
                        'rate' => $rate,
                        'label' => $rule->label,
                    ];
            }
        }

        $meta = array_merge($ruleMeta, $attrs['meta'] ?? [], ['seed_ref' => $attrs['seed_ref']]);

        $existing = ($sourceKey !== null
            ? LedgerTransaction::query()->where('source_key', $sourceKey)->first()
            : null)
            ?? LedgerTransaction::query()
                ->where('unit_id', $unit->id)
                ->where('meta->seed_ref', $attrs['seed_ref'])
                ->first();

        $payload = [
            'unit_id' => $unit->id,
            'booking_id' => $booking?->id,
            'category_id' => $category->id,
            'type' => $category->type,
            'treatment' => $category->treatment,
            'origin' => $attrs['origin'],
            'source_key' => $sourceKey,
            'description' => Str::limit($attrs['description'], 255, ''),
            'unit_amount' => $unitAmount,
            'quantity' => $qty,
            'amount' => round($unitAmount * $qty, 2),
            'transaction_date' => $attrs['transaction_date'],
            'audit_month' => $auditMonth,
            'adjusts_audit_month' => null,
            'channel' => $attrs['channel'],
            'is_overridden' => false,
            'meta' => $meta,
        ];

        if ($existing) {
            $existing->update($payload);
        } else {
            LedgerTransaction::create($payload);
        }
    }

    private function resolveRuleForSeed(Unit $unit, int $categoryId): ?FinancialRule
    {
        return FinancialRule::query()
            ->where('category_id', $categoryId)
            ->where(function ($q) use ($unit) {
                $q->where(fn ($sub) => $sub->where('scope', 'unit')->where('unit_id', $unit->id))
                    ->orWhere(fn ($sub) => $sub->where('scope', 'property')->where('property_id', $unit->property_id));
            })
            ->orderByDesc('is_active')
            ->orderByRaw("CASE scope WHEN 'unit' THEN 1 WHEN 'property' THEN 2 ELSE 3 END")
            ->orderBy('id')
            ->first();
    }

    /**
     * Deduplicates returning guests (Elias Palacios 4x, Jada Fuller 4x, Emmie Perry 2x).
     *
     * @param array<string, int> $cache
     */
    private function resolveGuestId(string $fullName, array &$cache): ?int
    {
        $clean = trim(preg_replace('/\s+/', ' ', $fullName) ?? '');
        if ($clean === '' || str_starts_with(strtolower($clean), 'guest of barbados') || strtoupper($clean) === "OWNER'S STAY") {
            return null;
        }

        $key = strtolower($clean);
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $parts = explode(' ', $clean, 2);
        $first = $parts[0];
        $last = $parts[1] ?? '';

        $guest = Guest::query()->firstOrCreate(
            ['first_name' => $first, 'last_name' => $last],
            ['tag' => 'regular'],
        );

        return $cache[$key] = $guest->id;
    }

    /** @return array<string, array{0: float, 1: float, 2: ?string}> */
    private function utilitiesData(): array
    {
        return [
            '2026-04-01' => [5.64, 0.00, null],
            '2026-05-01' => [13.64, 858.00, null],
            '2026-06-01' => [13.64, 594.00, null],
            '2026-07-01' => [13.64, 594.00, null],
            '2026-08-01' => [13.64, 462.00, null],
            '2026-09-01' => [5.64, 726.00, null],
            '2026-10-01' => [0.00, 396.00, null],
            '2026-11-01' => [45365.49, 264.00, 'SFELAPCO catch-up: PHP 38,495.00 (previous) + PHP 6,870.49 (current)'],
        ];
    }

    /** @return list<array{0: string, 1: string, 2: float}> */
    private function miscExpensesData(): array
    {
        return [
            // April 2026 (misc total: 55.00 + 200 Netflix = 255.00)
            ['2026-04-01', 'Sponge x 4', 40.00],
            ['2026-04-01', 'Trashbag', 15.00],
            // May 2026 (misc total: 225.00 + 200 Netflix = 425.00)
            ['2026-05-01', 'Sponge x 6', 60.00],
            ['2026-05-01', 'Trashbag x 5', 75.00],
            ['2026-05-01', 'Zonrox', 60.00],
            ['2026-05-01', 'Trashbag medium', 30.00],
            // June 2026 (misc total: 613.00 + 200 Netflix = 813.00)
            ['2026-06-01', 'Linen spray', 150.00],
            ['2026-06-01', 'Frame with wifi qr', 150.00],
            ['2026-06-01', 'Battery', 28.00],
            ['2026-06-01', 'Zonrox', 60.00],
            ['2026-06-01', 'Linen spray', 150.00],
            ['2026-06-01', 'Sponge x 3', 30.00],
            ['2026-06-01', 'Trashbag x 3', 45.00],
            // July 2026 (misc total: 300.00 + 200 Netflix = 500.00)
            ['2026-07-01', '5% (4,300) receipt request — Harlow Ryan Jun 14-15', 215.00],
            ['2026-07-01', 'Sponge x 4', 40.00],
            ['2026-07-01', 'Trashbag x 3', 45.00],
            // August 2026 (misc total: 1,235.00 + 200 Netflix = 1,435.00)
            ['2026-08-01', '5% (15,600) receipt request — Owner stay Jun 8-12', 780.00],
            ['2026-08-01', 'Reed diffuser x 2', 150.00],
            ['2026-08-01', 'Linen spray', 150.00],
            ['2026-08-01', 'Zonrox', 80.00],
            ['2026-08-01', 'Trashbag x 2', 30.00],
            ['2026-08-01', 'Sponge x 3', 45.00],
            // September 2026 (misc total: 50.00 + 200 Netflix = 250.00)
            ['2026-09-01', 'Trashbag x 2', 30.00],
            ['2026-09-01', 'Sponge x 2', 20.00],
            // October 2026 (misc total: 0.00 + 200 Netflix = 200.00)
            // November 2026 (misc total: 350.00 + 200 Netflix = 550.00)
            ['2026-11-01', 'Palit bedding request', 100.00],
            ['2026-11-01', 'Sink cover', 60.00],
            ['2026-11-01', 'Zonrox', 80.00],
            ['2026-11-01', 'Sponge x 5', 50.00],
            ['2026-11-01', 'Trashbag x 4', 60.00],
        ];
    }

    /**
     * All 115 cleaned bookings (106 confirmed, 8 canceled, 1 transferred -> canceled).
     *
     * @return list<array<string, mixed>>
     */
    private function bookingsData(): array
    {
        return [
            // ---- April 2026 (CSV AUDIT MONTH: 18 rows) ----
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-01 17:00:00', 'check_out' => '2026-04-02 12:00:00', 'contact' => 'Sis Zechariah', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 3800.00, 'deposit' => 2000.00, 'notes' => 'DP: 2000 - BAL: 1800 (PHP 300 agent rate). Fully paid.'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-02 15:00:00', 'check_out' => '2026-04-03 12:00:00', 'contact' => 'Rachel Leon', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3364.81, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-03 15:00:00', 'check_out' => '2026-04-04 12:00:00', 'contact' => 'Moshe Hunt', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4401.62, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-04 15:00:00', 'check_out' => '2026-04-05 16:00:00', 'contact' => 'Genevieve Rosario', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3974.62, 'notes' => 'Addtl 2 towels + 1 guest kit (150 paid). 4hr extend P1.2k paid cash c/o Erik (not in payout).'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-07 15:00:00', 'check_out' => '2026-04-08 12:00:00', 'contact' => 'Annalise Roy', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 3000.00, 'deposit' => 1500.00, 'notes' => 'DP: 1500 - BAL: 1500 upon check-in. Fully paid.'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-09 15:00:00', 'check_out' => '2026-04-10 12:00:00', 'contact' => 'Marcelo Garrison', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4300.00, 'deposit' => 2150.00, 'notes' => 'DP: 2150 paid - BAL: 2150 upon check-in.'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-11 15:00:00', 'check_out' => '2026-04-12 12:00:00', 'contact' => 'Rosa McMahon', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4109.77, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-15 15:00:00', 'check_out' => '2026-04-16 12:00:00', 'contact' => 'Jakob Moran', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-16 22:00:00', 'check_out' => '2026-04-17 12:00:00', 'contact' => 'Celeste Pacheco', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2930.12, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-18 15:00:00', 'check_out' => '2026-04-19 12:00:00', 'contact' => 'Erik Velez', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4086.91, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-19 15:00:00', 'check_out' => '2026-04-20 12:00:00', 'contact' => 'Julio Walters', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-20 15:00:00', 'check_out' => '2026-04-21 12:00:00', 'contact' => 'Samara Rose', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2637.98, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-22 15:00:00', 'check_out' => '2026-04-23 12:00:00', 'contact' => 'Hayden Vega', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3221.98, 'notes' => 'P300 parking paid via GCash.'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-24 15:00:00', 'check_out' => '2026-04-25 12:00:00', 'contact' => 'Porter Walton', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3795.05, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-25 15:00:00', 'check_out' => '2026-04-26 12:00:00', 'contact' => 'Scarlet Harrell', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3503.20, 'notes' => null],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-26 15:00:00', 'check_out' => '2026-04-27 12:00:00', 'contact' => 'Harrison Lester', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4100.00, 'deposit' => 2050.00, 'notes' => 'DP: 2050 - BAL: 2050. Fully paid.'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-28 15:00:00', 'check_out' => '2026-04-29 12:00:00', 'contact' => 'Averi Salas', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3221.98, 'notes' => 'P300 parking paid via GCash.'],
            ['csv_am' => '2026-04-01', 'check_in' => '2026-04-30 15:00:00', 'check_out' => '2026-05-01 12:00:00', 'contact' => 'Zaiden Roach', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3350.51, 'notes' => 'Crossover: CSV Apr -> Option B May.'],

            // ---- May 2026 (CSV AUDIT MONTH: 21 rows, 2 canceled) ----
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-01 15:00:00', 'check_out' => '2026-05-02 12:00:00', 'contact' => 'Lyanna Dudley', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3983.50, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-02 15:00:00', 'check_out' => '2026-05-03 12:00:00', 'contact' => "Ma'am Samuel", 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 3900.00, 'deposit' => 2250.00, 'notes' => 'DP: 2250 - BAL: 2250 less 300 agent fee (cash bal). Fully paid.'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-03 15:00:00', 'check_out' => '2026-05-04 12:00:00', 'contact' => 'Kamila Bryan', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2778.40, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-05 15:00:00', 'check_out' => '2026-05-08 12:00:00', 'contact' => 'Jaxtyn Gomez', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 9561.41, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-06 15:00:00', 'check_out' => '2026-05-07 12:00:00', 'contact' => 'Owner of Barbados 2328', 'ota' => 'direct', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'C/O Sis Joy — CANCELLED.'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-09 15:00:00', 'check_out' => '2026-05-11 12:00:00', 'contact' => 'Gloria McCarthy', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 6787.99, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-11 15:00:00', 'check_out' => '2026-05-12 14:00:00', 'contact' => 'Devin Chen', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3810.38, 'notes' => 'P600 2hr extend via GCash (added to payout).'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-14 15:00:00', 'check_out' => '2026-05-15 12:00:00', 'contact' => 'Valeria McCoy', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3070.25, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-16 15:00:00', 'check_out' => '2026-05-17 12:00:00', 'contact' => 'Jett Douglas', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4500.00, 'deposit' => 2550.00, 'notes' => 'With pet (Ace, Aspin). DP: 2550 + P300 pet - BAL: 2250.'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-17 15:00:00', 'check_out' => '2026-05-18 12:00:00', 'contact' => 'Elias Palacios', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3538.27, 'notes' => 'Addtl PHP 900 for 3hr extension (added to payout).'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-18 15:00:00', 'check_out' => '2026-05-19 12:00:00', 'contact' => 'Elias Palacios', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => 'Refunded PHP 1,250 half-day rate until 5pm (updated payout).'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-19 15:00:00', 'check_out' => '2026-05-20 12:00:00', 'contact' => 'Elias Palacios', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-20 15:00:00', 'check_out' => '2026-05-22 12:00:00', 'contact' => 'Bria Garza', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 5888.98, 'notes' => 'P600 parking paid via GCash.'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-23 15:00:00', 'check_out' => '2026-05-25 12:00:00', 'contact' => 'Isabella Carson', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'REASON: CANCELED FLIGHT.'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-23 15:00:00', 'check_out' => '2026-05-25 12:00:00', 'contact' => 'Jolene Cardenas', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 7371.70, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-25 15:00:00', 'check_out' => '2026-05-26 12:00:00', 'contact' => 'Rebekah Manning', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2778.40, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-26 15:00:00', 'check_out' => '2026-05-27 12:00:00', 'contact' => 'Seth Bell', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-27 15:00:00', 'check_out' => '2026-05-28 12:00:00', 'contact' => 'Melody Garcia', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3222.06, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-28 15:00:00', 'check_out' => '2026-05-29 12:00:00', 'contact' => 'Guest of Barbados 1105A - May 28-29', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 3300.00, 'deposit' => 1950.00, 'notes' => 'DP: 1950 - BAL: 1650 fully paid; less P300 agent fee not sent.'],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-29 15:00:00', 'check_out' => '2026-05-30 12:00:00', 'contact' => 'James Doyle', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3314.75, 'notes' => null],
            ['csv_am' => '2026-05-01', 'check_in' => '2026-05-30 15:00:00', 'check_out' => '2026-05-31 12:00:00', 'contact' => 'Annalise Vazquez', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4171.95, 'notes' => null],

            // ---- June 2026 (CSV AUDIT MONTH: 14 rows, 1 canceled) ----
            ['csv_am' => '2026-06-01', 'check_in' => '2026-05-31 15:00:00', 'check_out' => '2026-06-03 12:00:00', 'contact' => 'Jesse Shepherd', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 8508.50, 'notes' => null],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-03 15:00:00', 'check_out' => '2026-06-04 12:00:00', 'contact' => 'Katalina Quinn', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => null],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-05 15:00:00', 'check_out' => '2026-06-06 12:00:00', 'contact' => 'Rhys Graves', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4737.29, 'notes' => null],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-06 15:00:00', 'check_out' => '2026-06-07 12:00:00', 'contact' => 'Elle Mendez', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3983.50, 'notes' => '50 for 1 extra towel (paid).'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-07 15:00:00', 'check_out' => '2026-06-08 12:00:00', 'contact' => 'Arthur Vu', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.22, 'notes' => null],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-08 15:00:00', 'check_out' => '2026-06-12 12:00:00', 'contact' => "OWNER'S STAY", 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 15600.00, 'notes' => 'Paid owner stay (counted in Jun FB MBS & Aug 5% receipt request).'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-12 15:00:00', 'check_out' => '2026-06-13 12:00:00', 'contact' => 'Violet Small', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4461.87, 'source_inferred' => true, 'notes' => 'Blank source in CSV; verified Airbnb via Jun MBS.'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-13 15:00:00', 'check_out' => '2026-06-14 12:00:00', 'contact' => 'Rudy Barnett', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3606.60, 'notes' => null],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-14 15:00:00', 'check_out' => '2026-06-15 12:00:00', 'contact' => 'Harlow Ryan', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4300.00, 'deposit' => 3100.00, 'notes' => 'DP: 3100 paid - BAL: 1200.'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-18 15:00:00', 'check_out' => '2026-06-19 12:00:00', 'contact' => 'Harvey Spence', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2638.27, 'notes' => null],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-20 15:00:00', 'check_out' => '2026-06-21 12:00:00', 'contact' => 'Aislinn Castro', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4463.80, 'notes' => 'Extra 2 towels (100) + parking (300) = 400 paid.'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-21 15:00:00', 'check_out' => '2026-06-22 12:00:00', 'contact' => 'Jasper Richard', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'CANCELLED.'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-22 15:00:00', 'check_out' => '2026-06-23 12:00:00', 'contact' => 'Davina Harmon', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4542.36, 'notes' => 'Added 600 (2hr ext) + 300 (1hr ext) to payout.'],
            ['csv_am' => '2026-06-01', 'check_in' => '2026-06-27 15:00:00', 'check_out' => '2026-06-28 12:00:00', 'contact' => 'Roberto Harding', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4300.00, 'deposit' => 2150.00, 'notes' => 'DP: 2150 - BAL: 2150. Fully paid.'],

            // ---- July 2026 (CSV AUDIT MONTH: 12 rows, 1 canceled) ----
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-02 15:00:00', 'check_out' => '2026-07-04 12:00:00', 'contact' => 'Aniya Sanchez', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 6877.87, 'notes' => 'Altered from Jul 2-5 to Jul 2-4; span=2n (CSV col stale=3).'],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-04 15:00:00', 'check_out' => '2026-07-05 12:00:00', 'contact' => 'Joseph Kelly', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3898.46, 'notes' => 'Added 1 guest (added to payout).'],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-07 15:00:00', 'check_out' => '2026-07-08 12:00:00', 'contact' => 'Nelson Ford', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2705.92, 'notes' => null],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-11 15:00:00', 'check_out' => '2026-07-16 15:00:00', 'contact' => 'Crew Brock', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 15502.28, 'notes' => 'P900 3pm late out via Airbnb (added to payout).'],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-16 16:00:00', 'check_out' => '2026-07-17 12:00:00', 'contact' => 'Jada Fuller', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2705.92, 'notes' => null],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-17 15:00:00', 'check_out' => '2026-07-19 12:00:00', 'contact' => 'Andre Rose', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 7686.75, 'notes' => null],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-20 15:00:00', 'check_out' => '2026-07-21 12:00:00', 'contact' => 'Magnolia Gordon', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2705.92, 'notes' => null],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-21 15:00:00', 'check_out' => '2026-07-22 12:00:00', 'contact' => 'Karter Hopkins', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2705.92, 'notes' => null],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-22 15:00:00', 'check_out' => '2026-07-31 12:00:00', 'contact' => 'Briella McClure', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'CANCELED.'],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-23 17:00:00', 'check_out' => '2026-07-24 12:00:00', 'contact' => 'Jada Fuller', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3905.92, 'notes' => 'Extend 4hrs addtl 1,200 sa payout.'],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-25 15:00:00', 'check_out' => '2026-07-26 12:00:00', 'contact' => 'Gabriela & Samir Tapia', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3606.60, 'notes' => 'WITH PARKING.'],
            ['csv_am' => '2026-07-01', 'check_in' => '2026-07-26 15:00:00', 'check_out' => '2026-07-27 12:00:00', 'contact' => 'Rebecca Neal', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2705.92, 'notes' => null],

            // ---- August 2026 (CSV AUDIT MONTH: 14 rows, 2 canceled) ----
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-01 15:00:00', 'check_out' => '2026-08-02 12:00:00', 'contact' => 'Kane Beil', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3898.46, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-02 15:00:00', 'check_out' => '2026-08-03 12:00:00', 'contact' => 'Itzel Reynolds', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3432.65, 'notes' => 'P300 parking paid via GCash.'],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-05 15:00:00', 'check_out' => '2026-08-06 12:00:00', 'contact' => 'Vincent Stuart', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2995.84, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-06 15:00:00', 'check_out' => '2026-08-08 12:00:00', 'contact' => 'Stormi Montgomery', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 6877.85, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-08 15:00:00', 'check_out' => '2026-08-09 12:00:00', 'contact' => 'Maximiliano Copeland', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3898.46, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-09 15:00:00', 'check_out' => '2026-08-13 12:00:00', 'contact' => 'Reese Miller', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'CANCELED (CSV typo "Aug  at 3pm" fixed to Aug 9).'],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-12 16:00:00', 'check_out' => '2026-08-14 12:00:00', 'contact' => 'Dayana Horne', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 6068.99, 'notes' => 'Check-out fixed Aug 16 -> Aug 14 (2n) to resolve overlap with Zev Castaneda.'],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-14 15:00:00', 'check_out' => '2026-08-21 12:00:00', 'contact' => 'Zev Castaneda', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 22205.94, 'notes' => 'Add 1 night.'],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-21 15:00:00', 'check_out' => '2026-08-22 13:00:00', 'contact' => 'Keira Compton', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3314.75, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-22 15:00:00', 'check_out' => '2026-08-23 14:00:00', 'contact' => 'Abner Beck', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4498.46, 'notes' => 'Addtl PHP 600 for 2hr late check-out at 2pm (added to payout).'],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-27 15:00:00', 'check_out' => '2026-08-28 12:00:00', 'contact' => 'Truett Cameron', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2997.77, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-29 15:00:00', 'check_out' => '2026-08-31 12:00:00', 'contact' => 'Gia Sanford', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 7461.57, 'notes' => null],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-31 15:00:00', 'check_out' => '2026-09-01 12:00:00', 'contact' => 'Johanna Weeks', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'CANCELED.'],
            ['csv_am' => '2026-08-01', 'check_in' => '2026-08-31 15:00:00', 'check_out' => '2026-09-01 12:00:00', 'contact' => 'Julie Middleton', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2997.77, 'notes' => 'P600 for 2 parking via GCash. Crossover: CSV Aug -> Option B Sep.'],

            // ---- September 2026 (CSV AUDIT MONTH: 4 rows) ----
            ['csv_am' => '2026-09-01', 'check_in' => '2026-09-02 15:00:00', 'check_out' => '2026-09-04 12:00:00', 'contact' => 'Misael Ayala', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 7236.40, 'notes' => null],
            ['csv_am' => '2026-09-01', 'check_in' => '2026-09-05 15:00:00', 'check_out' => '2026-09-06 12:00:00', 'contact' => 'Blair Wiggins', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3444.95, 'notes' => null],
            ['csv_am' => '2026-09-01', 'check_in' => '2026-09-08 15:00:00', 'check_out' => '2026-09-14 12:00:00', 'contact' => 'Azariah Rocha', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 16994.33, 'notes' => 'Alteration: Sept 8-14, less P1,000 cash back (updated payout).'],
            ['csv_am' => '2026-09-01', 'check_in' => '2026-09-14 15:00:00', 'check_out' => '2026-09-30 12:00:00', 'contact' => 'Emmie Perry', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 44655.42, 'notes' => null],

            // ---- October 2026 (CSV AUDIT MONTH: 2 rows) ----
            ['csv_am' => '2026-10-01', 'check_in' => '2026-09-30 15:00:00', 'check_out' => '2026-10-30 12:00:00', 'contact' => 'Emmie Perry', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 80615.62, 'notes' => null],
            ['csv_am' => '2026-10-01', 'check_in' => '2026-10-31 15:00:00', 'check_out' => '2026-11-01 12:00:00', 'contact' => 'Waylon Flynn', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3898.71, 'notes' => 'Crossover: CSV Oct -> Option B Nov.'],

            // ---- November 2026 (CSV AUDIT MONTH: 13 rows, 1 transferred -> canceled) ----
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-01 15:00:00', 'check_out' => '2026-11-02 12:00:00', 'contact' => 'Agent Dorothy (FB Messenger)', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4200.00, 'deposit' => 2250.00, 'notes' => 'DP: 2250 - BAL: 1950 paid via GCash.'],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-02 15:00:00', 'check_out' => '2026-11-03 12:00:00', 'contact' => 'Quinn McKee', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2706.13, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-03 15:00:00', 'check_out' => '2026-11-10 12:00:00', 'contact' => 'Kori Mata', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 22774.79, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-11 15:00:00', 'check_out' => '2026-11-12 12:00:00', 'contact' => 'Ray Coleman', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2706.13, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-14 14:00:00', 'check_out' => '2026-11-15 11:00:00', 'contact' => 'Julia House', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3880.65, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-16 15:00:00', 'check_out' => '2026-11-17 12:00:00', 'contact' => 'Rocco Hall', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'Transferred to Barbados 2206 - NO ELECTRICITY.'],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-17 15:00:00', 'check_out' => '2026-11-18 12:00:00', 'contact' => 'Jada Fuller', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2706.13, 'notes' => 'Stitched from CSV continuation line 88.'],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-19 15:00:00', 'check_out' => '2026-11-20 12:00:00', 'contact' => 'Emery Sutton', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 3500.00, 'deposit' => 1750.00, 'notes' => 'DP: 1750 + 300 = 2050 - BAL: 1750 upon check-in. Companion: Kori Mata.'],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-21 14:00:00', 'check_out' => '2026-11-22 11:00:00', 'contact' => 'Izabella Logan', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4172.37, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-22 15:00:00', 'check_out' => '2026-11-26 12:00:00', 'contact' => 'Leah Love', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 12608.75, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-26 15:00:00', 'check_out' => '2026-11-29 12:00:00', 'contact' => 'Jeffrey Long', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 10375.95, 'notes' => null],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-29 15:00:00', 'check_out' => '2026-11-30 12:00:00', 'contact' => 'Jade Allen', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3724.42, 'notes' => 'Additional 2 pax (added to payout).'],
            ['csv_am' => '2026-11-01', 'check_in' => '2026-11-30 15:00:00', 'check_out' => '2026-12-01 12:00:00', 'contact' => 'Jada Fuller', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2706.13, 'notes' => 'Crossover: CSV Nov -> Option B Dec.'],

            // ---- December 2026 (CSV AUDIT MONTH: 15 rows, 1 canceled) ----
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-02 12:00:00', 'check_out' => '2026-12-04 12:00:00', 'contact' => 'Carter Villa', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 6968.98, 'notes' => 'P900 12pm early check-in via GCash (added to payout).'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-04 15:00:00', 'check_out' => '2026-12-05 12:00:00', 'contact' => 'Anders Navarro', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4180.65, 'notes' => 'Early check-in at 2pm - PHP 300 (added to payout).'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-05 15:00:00', 'check_out' => '2026-12-06 12:00:00', 'contact' => 'Winter Villalobos', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4464.09, 'notes' => 'P300 parking paid via GCash.'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-06 15:00:00', 'check_out' => '2026-12-09 13:00:00', 'contact' => 'Elias Palacios', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 8137.00, 'notes' => 'Additional 1 night Dec 8-9; span=3n (CSV col stale=1).'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-09 15:00:00', 'check_out' => '2026-12-10 12:00:00', 'contact' => 'Reuben Madden', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2851.08, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-10 15:00:00', 'check_out' => '2026-12-17 12:00:00', 'contact' => 'Violette Sandoval', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 20162.95, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-19 15:00:00', 'check_out' => '2026-12-20 12:00:00', 'contact' => 'Brantley Best', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3880.65, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-20 15:00:00', 'check_out' => '2026-12-23 12:00:00', 'contact' => 'Lexie Mata', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 8774.78, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-23 15:00:00', 'check_out' => '2026-12-25 12:00:00', 'contact' => 'Ray Young', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'CANCELED.'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-23 15:00:00', 'check_out' => '2026-12-24 12:00:00', 'contact' => 'Zoey Valdez', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 2851.08, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-24 15:00:00', 'check_out' => '2026-12-25 12:00:00', 'contact' => 'Kyler Henson', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 3432.70, 'source_inferred' => true, 'notes' => 'Unshifted CSV line 107. Added 1 guest, updated payout. Source inferred Airbnb.'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-25 15:00:00', 'check_out' => '2026-12-26 12:00:00', 'contact' => 'Kinslee Barrera', 'ota' => 'direct', 'status' => 'confirmed', 'amount' => 4600.00, 'deposit' => 2300.00, 'notes' => 'DP: 2300 - BAL: 2300 upon check-in. With pet (vax card pending).'],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-26 15:00:00', 'check_out' => '2026-12-27 12:00:00', 'contact' => 'Makai Owens', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 4172.37, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-27 15:00:00', 'check_out' => '2026-12-30 12:00:00', 'contact' => 'Amaya Mitchell', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 8774.78, 'notes' => null],
            ['csv_am' => '2026-12-01', 'check_in' => '2026-12-30 15:00:00', 'check_out' => '2027-01-01 12:00:00', 'contact' => 'Jaxon Herring', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 5889.24, 'notes' => 'Crossover: CSV Dec -> Option B Jan 2027.'],

            // ---- January 2027 (CSV AUDIT MONTH: 2 rows, 1 canceled) ----
            ['csv_am' => '2027-01-01', 'check_in' => '2027-01-13 15:00:00', 'check_out' => '2027-01-22 12:00:00', 'contact' => 'Denver Hardin', 'ota' => 'airbnb', 'status' => 'confirmed', 'amount' => 24670.35, 'notes' => null],
            ['csv_am' => '2027-01-01', 'check_in' => '2027-01-25 15:00:00', 'check_out' => '2027-02-15 12:00:00', 'contact' => 'Hassan Schultz', 'ota' => 'airbnb', 'status' => 'canceled', 'amount' => 0.00, 'notes' => 'CANCELED.'],
        ];
    }
}