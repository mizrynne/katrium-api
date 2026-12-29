<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Exceptions\ParkingOverlapException;
use App\Models\Booking;
use App\Models\LedgerTransaction;
use App\Models\ParkingRental;
use App\Models\ParkingSlot;
use App\Models\Property;
use App\Models\TransactionCategory;
use App\Models\Unit;
use App\Models\UnitStatement;
use App\Models\User;
use App\Services\FinancialSummaryService;
use App\Services\LedgerPostingService;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TransactionCategoriesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ParkingModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $partner;
    private Property $property;
    private Unit $unit1004A;
    private Unit $unit1621;
    private TransactionCategory $parkingFee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00', config('katrium.timezone', 'Asia/Manila')));

        $this->seed([
            RolesAndPermissionsSeeder::class,
            TransactionCategoriesSeeder::class,
        ]);

        $this->staff = User::factory()->create();
        $this->staff->assignRole(Role::findByName(RoleName::MANAGER->value, 'web'));
        $this->staff->givePermissionTo([
            'view:units',
            'manage:units',
            'view:bookings',
            'manage:bookings',
            'view:financials',
            'manage:financials',
        ]);

        $this->partner = User::factory()->create();
        $partnerRole = Role::query()->where('name', 'ilike', '%partner%')->first();
        $this->assertNotNull($partnerRole, 'No partner role found in roles table; set the exact role from app/Support/PartnerScope.php.');
        $this->partner->assignRole($partnerRole);
        $this->partner->givePermissionTo(['view:units', 'view:bookings', 'view:financials']);

        $this->property = Property::query()->create([
            'name' => 'Barbados',
            'base_rate' => '2000.00',
            'timezone' => 'Asia/Manila',
            'check_in_time' => '14:00:00',
            'check_out_time' => '12:00:00',
            'allows_parking' => true,
            'is_active' => true,
        ]);

        $this->unit1004A = Unit::query()->create([
            'property_id' => $this->property->id,
            'name' => 'Barbados 1004A',
            'base_rate' => '2500.00',
            'is_active' => true,
        ]);

        $this->unit1621 = Unit::query()->create([
            'property_id' => $this->property->id,
            'name' => 'Barbados 1621',
            'base_rate' => '2800.00',
            'partner_id' => $this->partner->id,
            'partner_share_percent' => '70.00',
            'is_active' => true,
        ]);

        $this->parkingFee = TransactionCategory::query()
            ->whereIn('slug', ['parking-fee', 'parking-rental'])
            ->firstOrFail();

        Sanctum::actingAs($this->staff);
    }

    public function test_cross_month_rental_prorates_with_pk_keys_and_exact_centavo_sum(): void
    {
        $slot = $this->makeSlot($this->unit1621->id, 'BAR-L2-21', monthlyDues: '1000.00');

        // Half-open [2026-11-29, 2026-12-02) = 3 days (2 in Nov, 1 in Dec), PHP 5,000.00
        $res = $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'Juan Dela Cruz',
            'rental_type' => 'custom',
            'starts_at' => '2026-11-29',
            'ends_at' => '2026-12-02',
            'total_amount' => 5000.00,
            'payment_status' => 'paid',
        ])->assertCreated();

        $rentalId = (int) $res->json('data.id');
        $this->assertSame(3, $res->json('data.days'));

        $rows = LedgerTransaction::query()
            ->active()
            ->where('parking_slot_id', $slot->id)
            ->orderBy('audit_month')
            ->get()
            ->keyBy(fn (LedgerTransaction $r) => $r->audit_month->toDateString());

        $this->assertCount(2, $rows);

        $nov = $rows->get('2026-11-01');
        $dec = $rows->get('2026-12-01');

        $this->assertSame("pk:{$rentalId}:{$slot->id}:{$this->parkingFee->id}:2026-11", $nov->source_key);
        $this->assertSame("pk:{$rentalId}:{$slot->id}:{$this->parkingFee->id}:2026-12", $dec->source_key);
        $this->assertSame($this->unit1621->id, $nov->unit_id);
        $this->assertSame($this->unit1621->id, $dec->unit_id);

        // Remainder plug check: intdiv(500000, 3) * 2 = 3333.32, remainder = 1666.68.
        // If ParkingRentalService uses intdiv(500000 * 2, 3), these shift by 1 centavo (3333.33 / 1666.67).
        $this->assertSame(333332, Money::cents($nov->amount));
        $this->assertSame(166668, Money::cents($dec->amount));
        $this->assertSame(500000, Money::cents($nov->amount) + Money::cents($dec->amount));

        // Touching half-open range [2026-12-02, 2026-12-05) must succeed.
        $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'Back-to-back Guest',
            'rental_type' => 'daily',
            'starts_at' => '2026-12-02',
            'ends_at' => '2026-12-05',
            'total_amount' => 900.00,
        ])->assertCreated();
    }

    public function test_overlapping_rental_returns_422_and_gist_constraint_blocks_direct_insert(): void
    {
        $slot = $this->makeSlot($this->unit1621->id, 'BAR-L2-22');

        $first = $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'First Parker',
            'rental_type' => 'daily',
            'starts_at' => '2026-12-10',
            'ends_at' => '2026-12-14',
            'total_amount' => 1200.00,
        ])->assertCreated();

        $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'Overlapping Parker',
            'rental_type' => 'daily',
            'starts_at' => '2026-12-13',
            'ends_at' => '2026-12-16',
            'total_amount' => 900.00,
        ])->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'parking_overlap');

        // Verify PostgreSQL itself enforces parking_rentals_no_overlap_excl even if service checks are bypassed.
        if (DB::getDriverName() === 'pgsql') {
            $caught = null;
            try {
                DB::transaction(function () use ($slot): void {
                    DB::table('parking_rentals')->insert([
                        'parking_slot_id' => $slot->id,
                        'renter_name' => 'Raw Insert Conflict',
                        'rental_type' => 'daily',
                        'starts_at' => '2026-12-11',
                        'ends_at' => '2026-12-12',
                        'total_amount' => 300.00,
                        'payment_status' => 'unpaid',
                        'status' => 'confirmed',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                });
            } catch (QueryException $e) {
                $caught = $e;
            }

            $this->assertInstanceOf(QueryException::class, $caught);
            $this->assertTrue(ParkingOverlapException::causedBy($caught));
        }

        // Cancelling the first rental frees the dates for a new confirmed rental.
        $this->deleteJson("/api/v1/parking-rentals/{$first->json('data.id')}")->assertOk();

        $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'Replacement Parker',
            'rental_type' => 'daily',
            'starts_at' => '2026-12-10',
            'ends_at' => '2026-12-14',
            'total_amount' => 1200.00,
        ])->assertCreated();
    }

    public function test_cross_unit_booking_credits_slot_unit_and_survives_booking_sync(): void
    {
        $slot1621 = $this->makeSlot($this->unit1621->id, 'BAR-L2-21');

        $booking1004A = Booking::query()->create([
            'unit_id' => $this->unit1004A->id,
            'ota_source' => 'direct',
            'sync_status' => 'not_applicable',
            'check_in' => '2026-11-10 14:00:00',
            'check_out' => '2026-11-13 12:00:00',
            'num_adults' => 2,
            'num_children' => 0,
            'status' => 'confirmed',
            'total_price' => '6000.00',
            'amount_paid' => '6000.00',
            'deposit' => '0.00',
            'price_source' => 'channel',
        ]);

        app(LedgerPostingService::class)->syncBooking($booking1004A);

        $res = $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot1621->id,
            'booking_id' => $booking1004A->id,
            'renter_name' => '1004A Guest',
            'vehicle_details' => ['model' => 'Vios', 'color' => 'White', 'plate_number' => 'ABC-1234'],
            'rental_type' => 'daily',
            'starts_at' => '2026-11-10',
            'ends_at' => '2026-11-13',
            'total_amount' => 900.00,
        ])->assertCreated();

        $pkRow = LedgerTransaction::query()
            ->active()
            ->where('parking_slot_id', $slot1621->id)
            ->where('audit_month', '2026-11-01')
            ->firstOrFail();

        $this->assertSame($this->unit1621->id, $pkRow->unit_id);
        $this->assertNull($pkRow->booking_id);
        $this->assertSame($booking1004A->id, (int) data_get($pkRow->meta, 'booking_id'));
        $this->assertSame($booking1004A->id, $res->json('data.booking_id'));

        $summary = app(FinancialSummaryService::class)->forMonth($this->staff, '2026-11-01');
        $byUnit = collect($summary['units'])->keyBy('unit.id');

        $this->assertSame(1, $byUnit[$this->unit1004A->id]['check_ins']);
        $this->assertSame(3, $byUnit[$this->unit1004A->id]['nights']);
        $this->assertSame(6000.0, (float) $byUnit[$this->unit1004A->id]['income']['total']);

        $this->assertSame(0, $byUnit[$this->unit1621->id]['check_ins']);
        $this->assertSame(0, $byUnit[$this->unit1621->id]['nights']);
        $this->assertSame(900.0, (float) $byUnit[$this->unit1621->id]['income']['total']);

        // Cancelling the 1004A condo booking must never auto-void 1621's parking ledger row.
        $booking1004A->update(['status' => 'canceled']);
        app(LedgerPostingService::class)->syncBooking($booking1004A->fresh());

        $this->assertNull($pkRow->fresh()->voided_at);
    }

    public function test_standalone_km_slot_hits_km_direct_and_is_hidden_from_partners(): void
    {
        $kmSlot = $this->makeSlot(null, 'BAR-KM-01', monthlyDues: '1000.00');

        $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $kmSlot->id,
            'renter_name' => 'External Monthly Parker',
            'rental_type' => 'monthly',
            'starts_at' => '2026-11-01',
            'ends_at' => '2026-12-01',
            'total_amount' => 3000.00,
        ])->assertCreated();

        // Generate monthly parking dues for closed month 2026-11 and verify idempotency.
        $this->postJson('/api/v1/parking-slots/generate-dues', [
            'audit_month' => '2026-11',
            'parking_slot_id' => $kmSlot->id,
        ])->assertOk()
            ->assertJsonPath('data.created', 1)
            ->assertJsonPath('data.skipped_existing', 0);

        $this->postJson('/api/v1/parking-slots/generate-dues', [
            'audit_month' => '2026-11',
            'parking_slot_id' => $kmSlot->id,
        ])->assertOk()
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.skipped_existing', 1);

        $duesCat = TransactionCategory::query()->where('slug', 'parking-dues-owner')->firstOrFail();
        $duesRow = LedgerTransaction::query()
            ->where('source_key', "mo:ps:{$kmSlot->id}:{$duesCat->id}:2026-11")
            ->firstOrFail();

        $this->assertNull($duesRow->unit_id);
        $this->assertSame($this->property->id, $duesRow->property_id);
        $this->assertSame('operating', $duesRow->treatment);

        $staffSummary = app(FinancialSummaryService::class)->forMonth($this->staff, '2026-11-01');

        $this->assertSame(0.0, (float) $staffSummary['totals']['income']);
        $this->assertSame(0.0, (float) $staffSummary['totals']['expenses']);
        $this->assertSame(3000.0, (float) $staffSummary['km_direct']['income']);
        $this->assertSame(1000.0, (float) $staffSummary['km_direct']['expenses']);
        $this->assertSame(2000.0, (float) $staffSummary['km_direct']['net']);
        $this->assertSame(2000.0, (float) $staffSummary['totals']['km_direct_net']);
        $this->assertEqualsWithDelta(
            $staffSummary['totals']['km_share'] + 2000.0,
            $staffSummary['totals']['km_total_net'],
            0.001,
        );

        // Partner must not see standalone KM slots or km_direct.
        Sanctum::actingAs($this->partner);

        $this->getJson('/api/v1/parking-slots')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/v1/parking-slots/{$kmSlot->id}")
            ->assertNotFound();

        $partnerSummary = app(FinancialSummaryService::class)->forMonth($this->partner, '2026-11-01');
        $this->assertNull($partnerSummary['km_direct']);
        $this->assertArrayNotHasKey('km_direct_net', $partnerSummary['totals']);
    }

    public function test_locked_month_edit_and_cancel_post_adj_rows_without_touching_pk_rows(): void
    {
        $slot = $this->makeSlot($this->unit1621->id, 'BAR-L2-21');

        $res = $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'October Parker',
            'rental_type' => 'daily',
            'starts_at' => '2026-10-15',
            'ends_at' => '2026-10-20',
            'total_amount' => 1500.00,
        ])->assertCreated();

        $rentalId = (int) $res->json('data.id');
        $octPkRow = LedgerTransaction::query()
            ->where('source_key', "pk:{$rentalId}:{$slot->id}:{$this->parkingFee->id}:2026-10")
            ->firstOrFail();

        // Lock October 2026 for unit 1621; November 2026 remains the earliest open month.
        UnitStatement::query()->create([
            'unit_id' => $this->unit1621->id,
            'audit_month' => '2026-10-01',
            'status' => 'approved',
            'partner_id' => $this->partner->id,
            'partner_share_percent' => '70.00',
            'approved_by' => $this->staff->id,
            'approved_at' => now(),
        ]);

        // Edit total_amount 1500 -> 2000 (+500 adjustment into 2026-11).
        $this->patchJson("/api/v1/parking-rentals/{$rentalId}", [
            'total_amount' => 2000.00,
        ])->assertOk();

        $octPkRow->refresh();
        $this->assertNull($octPkRow->voided_at);
        $this->assertSame(150000, Money::cents($octPkRow->amount));

        $adjAfterEdit = LedgerTransaction::query()
            ->active()
            ->where('origin', 'adjustment')
            ->where('parking_slot_id', $slot->id)
            ->get();

        $resKey = "pk:{$rentalId}:{$slot->id}:{$this->parkingFee->id}:res";

        $this->assertCount(1, $adjAfterEdit);
        $this->assertStringStartsWith('adj:', (string) $adjAfterEdit->first()->source_key);
        $this->assertSame('2026-11-01', $adjAfterEdit->first()->audit_month->toDateString());
        $this->assertSame('2026-10-01', $adjAfterEdit->first()->adjusts_audit_month->toDateString());
        $this->assertSame($resKey, data_get($adjAfterEdit->first()->meta, 'adjusts_key'));
        $this->assertSame(50000, Money::cents($adjAfterEdit->first()->amount));

        // Cancel rental: locked October pk: row stays untouched; open adjustments net to -1500.00.
        $this->deleteJson("/api/v1/parking-rentals/{$rentalId}")->assertOk();

        $octPkRow->refresh();
        $this->assertNull($octPkRow->voided_at);
        $this->assertSame(150000, Money::cents($octPkRow->amount));

        $netAdjCents = LedgerTransaction::query()
            ->active()
            ->where('origin', 'adjustment')
            ->where('parking_slot_id', $slot->id)
            ->where('meta->parking_rental_id', $rentalId)
            ->get()
            ->sum(fn (LedgerTransaction $r) => Money::cents($r->amount));

        $this->assertSame(-150000, $netAdjCents);
    }

    public function test_unlocked_month_cancel_auto_voids_pk_row_and_blocks_unit_reassignment(): void
    {
        $slot = $this->makeSlot($this->unit1621->id, 'BAR-L2-99');

        $res = $this->postJson('/api/v1/parking-rentals', [
            'parking_slot_id' => $slot->id,
            'renter_name' => 'December Parker',
            'rental_type' => 'daily',
            'starts_at' => '2026-12-18',
            'ends_at' => '2026-12-20',
            'total_amount' => 600.00,
        ])->assertCreated();

        $rentalId = (int) $res->json('data.id');

        // Reassigning unit_id once rentals exist must return 409.
        $this->patchJson("/api/v1/parking-slots/{$slot->id}", [
            'unit_id' => $this->unit1004A->id,
        ])->assertStatus(409);

        $this->deleteJson("/api/v1/parking-rentals/{$rentalId}")->assertOk();

        $this->assertSame('cancelled', ParkingRental::query()->findOrFail($rentalId)->status);
        $this->assertNotNull(
            LedgerTransaction::query()
                ->where('source_key', "pk:{$rentalId}:{$slot->id}:{$this->parkingFee->id}:2026-12")
                ->firstOrFail()
                ->voided_at
        );
        $this->assertSame(
            0,
            LedgerTransaction::query()
                ->where('origin', 'adjustment')
                ->where('parking_slot_id', $slot->id)
                ->count()
        );
    }

    private function makeSlot(?int $unitId, string $code, ?string $monthlyDues = null): ParkingSlot
    {
        $slot = ParkingSlot::query()->create([
            'property_id' => $this->property->id,
            'unit_id' => $unitId,
            'code' => $code,
            'label' => "Slot {$code}",
            'default_daily_rate' => '300.00',
            'monthly_dues' => $monthlyDues,
            'is_active' => true,
        ]);

        // Backdate created_at so generate-dues for 2026-11 passes the created_at < 2026-12-01 cutoff.
        $slot->forceFill([
            'created_at' => Carbon::parse('2026-10-01 09:00:00', config('katrium.timezone', 'Asia/Manila'))->utc(),
            'updated_at' => Carbon::parse('2026-10-01 09:00:00', config('katrium.timezone', 'Asia/Manila'))->utc(),
        ])->saveQuietly();

        return $slot;
    }
}