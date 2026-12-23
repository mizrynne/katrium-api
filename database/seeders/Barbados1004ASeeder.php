<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Booking;
use App\Models\FinancialRule;
use App\Models\Guest;
use App\Models\LedgerTransaction;
use App\Models\Property;
use App\Models\TransactionCategory;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeds Unit Barbados 1004A (Azure North Haven Suite, San Fernando, Pampanga)
 * using the sanitized CSVs from KM Staycations' spreadsheets.
 *
 * Reconciliation settings:
 * - May 2026 Miscellaneous uses Expenses.csv (PHP 240.00) instead of MBS (PHP 230.00).
 * - March 2026 includes one flagged placeholder FB row (PHP 2,500.00, 1 night) so totals
 *   match Monthly Balance Statement.csv unless INCLUDE_MARCH_MBS_GAP is set to false.
 * - Off-payout parking/add-ons stay in booking/meta notes (not added to ledger totals).
 *
 * Run: php artisan db:seed --class=Barbados1004ASeeder
 */
class Barbados1004ASeeder extends Seeder
{
    private const INCLUDE_MARCH_MBS_GAP = true;

    private const BOOKINGS_CSV = 'seeders/data/barbados_1004a_bookings_cleaned.csv';
    private const EXPENSES_CSV = 'seeders/data/barbados_1004a_expenses_cleaned.csv';

    /**
     * Monthly fixed & utility entries from Monthly Balance Statement.csv (Mar-Nov 2026).
     * Water is seeded explicitly as 0.00 in March & April so those months pass the
     * requires_monthly_entry approval gate.
     */
    private const MONTHLY_UTILITIES = [
        '2026-03-01' => ['internet' => 749.00, 'electric' => 662.48,  'water' => 0.00],
        '2026-04-01' => ['internet' => 749.00, 'electric' => 2995.18, 'water' => 0.00],
        '2026-05-01' => ['internet' => 749.00, 'electric' => 5594.45, 'water' => 330.00],
        '2026-06-01' => ['internet' => 749.00, 'electric' => 6011.38, 'water' => 462.00],
        '2026-07-01' => ['internet' => 749.00, 'electric' => 5358.14, 'water' => 462.00],
        '2026-08-01' => ['internet' => 749.00, 'electric' => 4389.29, 'water' => 462.00],
        '2026-09-01' => ['internet' => 749.00, 'electric' => 3903.84, 'water' => 528.00],
        '2026-10-01' => ['internet' => 749.00, 'electric' => 3509.02, 'water' => 396.00],
        '2026-11-01' => ['internet' => 749.00, 'electric' => 4577.04, 'water' => 198.00],
    ];

    /**
     * One-off partner settlement deductions from Barbados 1004A - PDF.pdf (November 2026).
     * Yields remittance: 18,676.64 + 2,461.00 - 3,161.35 - 10,000.00 = PHP 7,976.29.
     */
    private const OWNER_SETTLEMENTS = [
        [
            'audit_month' => '2026-11-01',
            'category_slug' => 'owner-settlement',
            'description' => 'Association Dues Pay for The Owner',
            'amount' => 3161.35,
            'transaction_date' => '2026-11-30',
            'seed_ref' => 'BAR1004A-OS-202611-HOA',
        ],
        [
            'audit_month' => '2026-11-01',
            'category_slug' => 'owner-settlement',
            'description' => 'Sponsorship Yearend Party',
            'amount' => 10000.00,
            'transaction_date' => '2026-11-30',
            'seed_ref' => 'BAR1004A-OS-202611-PARTY',
        ],
    ];

    public function run(): void
    {
        $bookingsRows = $this->readCsv(database_path(self::BOOKINGS_CSV));
        $expensesRows = $this->readCsv(database_path(self::EXPENSES_CSV));

        DB::transaction(function () use ($bookingsRows, $expensesRows): void {
            // 1. Partner User (synthetic email — safe for capstone/demo seeding)
            $partner = User::firstOrCreate(
                ['email' => 'evie.nielsen@example.test'],
                [
                    'name' => 'Evie Nielsen',
                    'is_active' => true,
                ]
            );

            if (method_exists($partner, 'hasRole') && ! $partner->hasRole('Partner')) {
                $partner->assignRole('Partner');
            }

            // 2. Property
            $property = Property::firstOrCreate(
                ['code' => 'AZNH'],
                [
                    'name' => 'Azure North Haven Suite',
                    'currency' => 'PHP',
                    'timezone' => 'Asia/Manila',
                    'city' => 'San Fernando',
                    'state' => 'Pampanga',
                    'country' => 'PH',
                    'check_in_time' => '15:00',
                    'check_out_time' => '12:00',
                    'is_active' => true,
                ]
            );

            // 3. Unit (Barbados 1004A)
            $unit = Unit::updateOrCreate(
                [
                    'property_id' => $property->id,
                    'unit_number' => '1004A',
                ],
                [
                    'name' => 'Barbados 1004A',
                    'unit_number' => '1004A',
                    'code' => 'EN-AZNH',
                    'owner_code' => 'EN',
                    'partner_id' => $partner->id,
                    'partner_share_percent' => 70.00,
                    'qty' => 1,
                    'capacity' => 4,
                    'is_active' => true,
                ]
            );

            // 4. Categories (align slugs with your existing TransactionCategorySeeder if needed)
            $categories = $this->seedCategories();

            // 5. Financial Rules (scoped to this property/unit)
            $this->seedFinancialRules($property, $unit, $categories);

            // 6. Bookings + Guest deduplication + Booking-linked Ledger rows
            $guestCache = [];
            $seededBookings = 0;

            foreach ($bookingsRows as $row) {
                $rowType = $row['row_type'];
                if ($rowType === 'mbs_reconciliation_gap' && ! self::INCLUDE_MARCH_MBS_GAP) {
                    continue;
                }

                $sourceRow = $row['source_row'];
                $auditMonth = $row['audit_month'];
                $nights = $row['nights'] !== '' ? (int) $row['nights'] : 0;
                $payout = (float) $row['payout_amount'];
                $otaSource = $row['ota_source'] ?: 'direct';
                $status = $row['status'];

                $guestId = $this->resolveGuestId($row['guest_full_name'], $guestCache);

                $checkIn = Carbon::parse($row['check_in'], 'Asia/Manila');
                $checkOut = Carbon::parse($row['check_out'], 'Asia/Manila');
                $seedKey = 'BAR1004A-' . $sourceRow;

                // Use channel_confirmation_code as an idempotent key for imported CSV rows.
                $booking = Booking::updateOrCreate(
                    [
                        'unit_id' => $unit->id,
                        'channel_confirmation_code' => $seedKey,
                    ],
                    [
                        'guest_id' => $guestId,
                        'ota_source' => $otaSource,
                        'status' => $status,
                        'check_in' => $checkIn,
                        'check_out' => $checkOut,
                        'num_adults' => 2,
                        'num_children' => 0,
                        'total_price' => $payout,
                        'amount_paid' => in_array($rowType, ['booking', 'rebooking_hold', 'mbs_reconciliation_gap'], true) ? $payout : 0.00,
                        'deposit' => 0.00,
                        'commission_amount' => 0.00,
                    ]
                );

                $seededBookings++;
                $txDate = $checkIn->toDateString();

                // Revenue: Ma'am Norah PHP 500 hold -> forfeited_deposit (no room-rate row, no per-booking fees).
                if ($rowType === 'rebooking_hold' && $payout > 0) {
                    $this->upsertLedgerRow($unit, $booking, $categories['forfeited-deposit'], [
                        'description' => sprintf('Rebooking hold — %s (%s)', $row['guest_full_name'] ?: 'Guest', $row['source_row']),
                        'unit_amount' => $payout,
                        'quantity' => 1.00,
                        'transaction_date' => $txDate,
                        'audit_month' => $auditMonth,
                        'channel' => $otaSource,
                        'origin' => 'manual',
                        'meta' => $this->buildMeta($row),
                        'seed_ref' => $seedKey . '-HOLD',
                    ]);
                    continue;
                }

                // Skip cancelled & change-date rows for revenue and variable expenses.
                if (! in_array($rowType, ['booking', 'mbs_reconciliation_gap'], true)) {
                    continue;
                }

                // Room-rate income (skip creating PHP 0 row for Korbin Wade R065).
                if ($payout > 0) {
                    $this->upsertLedgerRow($unit, $booking, $categories['room-rate'], [
                        'description' => sprintf(
                            '%s — %s (%d night%s)',
                            $rowType === 'mbs_reconciliation_gap' ? 'MBS reconciliation gap' : 'Accommodation payout',
                            $row['guest_full_name'] ?: 'Unnamed Guest',
                            $nights,
                            $nights === 1 ? '' : 's'
                        ),
                        'unit_amount' => $payout,
                        'quantity' => 1.00,
                        'transaction_date' => $txDate,
                        'audit_month' => $auditMonth,
                        'channel' => $otaSource,
                        'origin' => 'booking',
                        'meta' => $this->buildMeta($row),
                        'seed_ref' => $seedKey . '-REV',
                    ]);
                }

                // Per-booking variable expenses (Cleaning PHP 600, Ads PHP 100, Guest Treats PHP 100).
                $this->upsertLedgerRow($unit, $booking, $categories['cleaning-laundry'], [
                    'description' => "Cleaning & Laundry ({$sourceRow})",
                    'unit_amount' => 600.00,
                    'quantity' => 1.00,
                    'transaction_date' => $txDate,
                    'audit_month' => $auditMonth,
                    'channel' => $otaSource,
                    'origin' => 'rule',
                    'meta' => ['source_row' => $sourceRow],
                    'seed_ref' => $seedKey . '-CLEAN',
                ]);

                $this->upsertLedgerRow($unit, $booking, $categories['ads-share'], [
                    'description' => "Ads Share ({$sourceRow})",
                    'unit_amount' => 100.00,
                    'quantity' => 1.00,
                    'transaction_date' => $txDate,
                    'audit_month' => $auditMonth,
                    'channel' => $otaSource,
                    'origin' => 'rule',
                    'meta' => ['source_row' => $sourceRow],
                    'seed_ref' => $seedKey . '-ADS',
                ]);

                $this->upsertLedgerRow($unit, $booking, $categories['guest-treats'], [
                    'description' => "Guest Treats & Amenities ({$sourceRow})",
                    'unit_amount' => 100.00,
                    'quantity' => 1.00,
                    'transaction_date' => $txDate,
                    'audit_month' => $auditMonth,
                    'channel' => $otaSource,
                    'origin' => 'rule',
                    'meta' => ['source_row' => $sourceRow],
                    'seed_ref' => $seedKey . '-TREATS',
                ]);

                // Per-night Prorated Association Dues (PHP 107/night, owner_addback = true).
                if ($nights > 0) {
                    $this->upsertLedgerRow($unit, $booking, $categories['prorated-assoc-dues'], [
                        'description' => "Prorated Assoc Dues ({$sourceRow}, {$nights}n)",
                        'unit_amount' => 107.00,
                        'quantity' => (float) $nights,
                        'transaction_date' => $txDate,
                        'audit_month' => $auditMonth,
                        'channel' => $otaSource,
                        'origin' => 'rule',
                        'meta' => ['source_row' => $sourceRow, 'raw_nights' => $row['raw_nights']],
                        'seed_ref' => $seedKey . '-DUES',
                    ]);
                }
            }

            // 7. Monthly fixed & utility entries (Mar-Nov 2026)
            foreach (self::MONTHLY_UTILITIES as $auditMonth => $bills) {
                $monthEnd = Carbon::parse($auditMonth, 'Asia/Manila')->endOfMonth()->toDateString();
                $ym = Carbon::parse($auditMonth)->format('Ym');

                $this->upsertLedgerRow($unit, null, $categories['internet'], [
                    'description' => 'Internet Fee (Globe)',
                    'unit_amount' => $bills['internet'],
                    'quantity' => 1.00,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $auditMonth,
                    'channel' => null,
                    'origin' => 'rule',
                    'meta' => ['source' => 'mbs_csv'],
                    'seed_ref' => "BAR1004A-UTIL-{$ym}-NET",
                ]);

                $this->upsertLedgerRow($unit, null, $categories['electric'], [
                    'description' => 'Electric Fee (SFELAPCO)',
                    'unit_amount' => $bills['electric'],
                    'quantity' => 1.00,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $auditMonth,
                    'channel' => null,
                    'origin' => 'manual',
                    'meta' => ['source' => 'mbs_csv'],
                    'seed_ref' => "BAR1004A-UTIL-{$ym}-ELEC",
                ]);

                $this->upsertLedgerRow($unit, null, $categories['water'], [
                    'description' => $bills['water'] == 0.0
                        ? 'Water Bill (₱0.00 billed)'
                        : 'Water Bill',
                    'unit_amount' => $bills['water'],
                    'quantity' => 1.00,
                    'transaction_date' => $monthEnd,
                    'audit_month' => $auditMonth,
                    'channel' => null,
                    'origin' => 'manual',
                    'meta' => ['source' => 'mbs_csv'],
                    'seed_ref' => "BAR1004A-UTIL-{$ym}-WATER",
                ]);
            }

            // 8. Itemized Miscellaneous expenses (Expenses.csv — May 2026 = PHP 240.00)
            foreach ($expensesRows as $idx => $exp) {
                $auditMonth = $exp['audit_month'];
                $monthEnd = Carbon::parse($auditMonth, 'Asia/Manila')->endOfMonth()->toDateString();
                $ym = Carbon::parse($auditMonth)->format('Ym');
                $catSlug = $exp['category_hint'] === 'misc-netflix' ? 'misc-netflix' : 'misc';

                $this->upsertLedgerRow($unit, null, $categories[$catSlug], [
                    'description' => $exp['item_clean'],
                    'unit_amount' => (float) $exp['unit_amount'],
                    'quantity' => (float) $exp['quantity'],
                    'transaction_date' => $monthEnd,
                    'audit_month' => $auditMonth,
                    'channel' => null,
                    'origin' => $exp['category_hint'] === 'misc-netflix' ? 'rule' : 'manual',
                    'meta' => [
                        'source' => $exp['source'],
                        'item_raw' => $exp['item_raw'],
                    ],
                    'seed_ref' => sprintf('BAR1004A-MISC-%s-%02d', $ym, $idx + 1),
                ]);
            }

            // 9. November 2026 Owner Settlements (matches PDF remittance PHP 7,976.29)
            foreach (self::OWNER_SETTLEMENTS as $os) {
                $this->upsertLedgerRow($unit, null, $categories[$os['category_slug']], [
                    'description' => $os['description'],
                    'unit_amount' => $os['amount'],
                    'quantity' => 1.00,
                    'transaction_date' => $os['transaction_date'],
                    'audit_month' => $os['audit_month'],
                    'channel' => null,
                    'origin' => 'manual',
                    'meta' => ['source' => 'november_2026_pdf'],
                    'seed_ref' => $os['seed_ref'],
                ]);
            }

            $this->command?->info(
                sprintf(
                    'Seeded Barbados 1004A: %d bookings, %d unique guests, %d misc items (May Misc = PHP 240.00).',
                    $seededBookings,
                    count($guestCache),
                    count($expensesRows)
                )
            );
        });
    }

    /**
     * @return array<string, TransactionCategory>
     */
    private function seedCategories(): array
    {
        $defs = [
            ['slug' => 'room-rate',           'name' => 'Room Rate',                 'type' => 'income',  'treatment' => 'operating',        'statement_line' => 'room_rate',         'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 10],
            ['slug' => 'forfeited-deposit',   'name' => 'Forfeited Deposit',         'type' => 'income',  'treatment' => 'operating',        'statement_line' => 'forfeited_deposit', 'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 20],
            ['slug' => 'cleaning-laundry',    'name' => 'Cleaning & Laundry',        'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'cleaning',          'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 100],
            ['slug' => 'ads-share',           'name' => 'Ads Share',                 'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'ads',               'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 110],
            ['slug' => 'guest-treats',        'name' => 'Guest Treats & Amenities',  'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'treats',            'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 120],
            ['slug' => 'internet',            'name' => 'Internet Fee',              'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'internet',          'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 130],
            ['slug' => 'electric',            'name' => 'Electric Fee',              'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'electric',          'owner_addback' => false, 'requires_monthly_entry' => true,  'is_system_locked' => true,  'sort_order' => 140],
            ['slug' => 'water',               'name' => 'Water Bill',                'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'water',             'owner_addback' => false, 'requires_monthly_entry' => true,  'is_system_locked' => true,  'sort_order' => 150],
            ['slug' => 'prorated-assoc-dues', 'name' => 'Prorated Assoc Dues',       'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'assoc_dues',        'owner_addback' => true,  'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 160],
            ['slug' => 'misc-netflix',        'name' => 'Netflix Subscription',      'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'misc',              'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => false, 'sort_order' => 170],
            ['slug' => 'misc',                'name' => 'Miscellaneous',             'type' => 'expense', 'treatment' => 'operating',        'statement_line' => 'misc',              'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 180],
            ['slug' => 'owner-settlement',    'name' => 'Owner Settlement',          'type' => 'expense', 'treatment' => 'owner_settlement', 'statement_line' => 'owner_settlement',  'owner_addback' => false, 'requires_monthly_entry' => false, 'is_system_locked' => true,  'sort_order' => 200],
        ];

        $map = [];
        foreach ($defs as $def) {
            $map[$def['slug']] = TransactionCategory::firstOrCreate(
                ['slug' => $def['slug']],
                array_merge($def, ['is_active' => true])
            );
        }

        return $map;
    }

    /**
     * @param array<string, TransactionCategory> $categories
     */
    private function seedFinancialRules(Property $property, Unit $unit, array $categories): void
    {
        $rules = [
            ['category' => 'cleaning-laundry',    'scope' => 'property', 'property_id' => $property->id, 'unit_id' => null,      'rule_type' => 'flat_per_booking', 'amount' => 600.00, 'label' => 'Cleaning & Laundry'],
            ['category' => 'ads-share',           'scope' => 'property', 'property_id' => $property->id, 'unit_id' => null,      'rule_type' => 'flat_per_booking', 'amount' => 100.00, 'label' => 'Ads Share'],
            ['category' => 'guest-treats',        'scope' => 'property', 'property_id' => $property->id, 'unit_id' => null,      'rule_type' => 'flat_per_booking', 'amount' => 100.00, 'label' => 'Guest Treats'],
            ['category' => 'prorated-assoc-dues', 'scope' => 'unit',     'property_id' => null,          'unit_id' => $unit->id, 'rule_type' => 'flat_per_night',   'amount' => 107.00, 'label' => 'Prorated Assoc Dues'],
            ['category' => 'internet',            'scope' => 'unit',     'property_id' => null,          'unit_id' => $unit->id, 'rule_type' => 'flat_monthly',     'amount' => 749.00, 'label' => 'Internet Fee (Globe)'],
            ['category' => 'misc-netflix',        'scope' => 'unit',     'property_id' => null,          'unit_id' => $unit->id, 'rule_type' => 'flat_monthly',     'amount' => 200.00, 'label' => 'Netflix'],
        ];

        foreach ($rules as $rule) {
            FinancialRule::updateOrCreate(
                [
                    'category_id' => $categories[$rule['category']]->id,
                    'scope' => $rule['scope'],
                    'property_id' => $rule['property_id'],
                    'unit_id' => $rule['unit_id'],
                ],
                [
                    'rule_type' => $rule['rule_type'],
                    'amount' => $rule['amount'],
                    'percent' => null,
                    'monthly_cap' => null,
                    'label' => $rule['label'],
                    'is_active' => true,
                ]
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

        $ym = $attrs['audit_month'] instanceof \DateTimeInterface
            ? $attrs['audit_month']->format('Y-m')
            : substr((string) $attrs['audit_month'], 0, 7);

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
            'audit_month' => $attrs['audit_month'],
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
     * Deduplicates returning guests (e.g., Xiomara Carlson, Adelina McConnell, Ari Corona).
     *
     * @param array<string, int> $cache
     */
    private function resolveGuestId(string $fullName, array &$cache): ?int
    {
        $clean = trim($fullName);
        if ($clean === '') {
            return null;
        }

        $key = Str::lower($clean);
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        $parts = preg_split('/\s+/', $clean, 2) ?: [$clean];
        $firstName = $parts[0];
        $lastName = $parts[1] ?? null;

        $guest = Guest::firstOrCreate(
            [
                'first_name' => $firstName,
                'last_name' => $lastName,
            ],
            [
                'country' => 'PH',
                'tag' => 'regular',
                'total_stays' => +1,
            ]
        );

        return $cache[$key] = $guest->id;
    }

    /**
     * @param array<string, string> $row
     * @return array<string, mixed>
     */
    private function buildMeta(array $row): array
    {
        return array_filter([
            'source_row' => $row['source_row'],
            'raw_source' => $row['raw_source'] !== '' ? $row['raw_source'] : null,
            'endorsement_status' => $row['endorsement_status'] !== '' ? $row['endorsement_status'] : null,
            'self_checkin_sent' => $row['self_checkin_sent'] !== '' ? $row['self_checkin_sent'] === 'true' : null,
            'raw_companions' => $row['raw_companions'] !== '' ? $row['raw_companions'] : null,
            'special_notes' => $row['special_notes'] !== '' ? $row['special_notes'] : null,
            'cleaning_flags' => $row['cleaning_flags'] !== '' ? $row['cleaning_flags'] : null,
        ], static fn ($v) => $v !== null);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readCsv(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Missing seed CSV file: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open CSV file: {$path}");
        }

        $header = fgetcsv($handle);
        if (! is_array($header)) {
            fclose($handle);
            throw new RuntimeException("CSV header missing: {$path}");
        }

        // Strip UTF-8 BOM if present on the first header column.
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null] || count($line) !== count($header)) {
                continue;
            }
            $rows[] = array_combine($header, array_map(static fn ($v) => trim((string) $v), $line));
        }

        fclose($handle);

        return $rows;
    }
}