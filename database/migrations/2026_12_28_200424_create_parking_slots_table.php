<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parking_slots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('label', 100);
            $table->string('level', 40)->nullable();
            $table->string('slot_number', 40)->nullable();
            $table->decimal('default_daily_rate', 10, 2)->default(0);
            $table->decimal('default_monthly_rate', 10, 2)->nullable();
            $table->decimal('monthly_dues', 10, 2)->nullable();
            $table->decimal('partner_share_percent', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['property_id', 'is_active']);
            $table->index('unit_id');
        });

        Schema::create('parking_rentals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parking_slot_id')->constrained('parking_slots')->restrictOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->string('renter_name', 150);
            $table->string('renter_contact', 100)->nullable();
            $table->jsonb('vehicle_details')->nullable();
            $table->enum('rental_type', ['daily', 'monthly', 'custom'])->default('daily');
            $table->date('starts_at');
            $table->date('ends_at');
            $table->decimal('total_amount', 12, 2);
            $table->enum('payment_status', ['unpaid', 'partial', 'paid'])->default('unpaid');
            $table->string('payment_method', 40)->nullable();
            $table->string('reference_no', 100)->nullable();
            $table->enum('status', ['confirmed', 'cancelled'])->default('confirmed');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['parking_slot_id', 'status']);
            $table->index('booking_id');
        });

        Schema::table('ledger_transactions', function (Blueprint $table): void {
            $table->foreignId('parking_slot_id')->nullable()->after('unit_id')->constrained('parking_slots')->restrictOnDelete();
            $table->foreignId('property_id')->nullable()->after('parking_slot_id')->constrained('properties')->restrictOnDelete();

            $table->index('parking_slot_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('UPDATE ledger_transactions lt SET property_id = u.property_id FROM units u WHERE lt.unit_id = u.id AND lt.property_id IS NULL');
            DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
            DB::statement('ALTER TABLE parking_rentals ADD CONSTRAINT parking_rentals_dates_chk CHECK (ends_at > starts_at)');
            DB::statement('ALTER TABLE parking_rentals ADD CONSTRAINT parking_rentals_amount_chk CHECK (total_amount >= 0)');
            DB::statement(<<<'SQL'
                ALTER TABLE parking_rentals
                ADD CONSTRAINT parking_rentals_no_overlap_excl
                EXCLUDE USING gist (
                    parking_slot_id WITH =,
                    daterange(starts_at, ends_at, '[)') WITH &&
                ) WHERE (status = 'confirmed')
            SQL);

            DB::statement('ALTER TABLE ledger_transactions ALTER COLUMN unit_id DROP NOT NULL');
            DB::statement('CREATE INDEX ledger_property_month_active_idx ON ledger_transactions (property_id, audit_month) WHERE voided_at IS NULL');
            DB::statement('ALTER TABLE ledger_transactions ADD CONSTRAINT ledger_owner_target_chk CHECK (unit_id IS NOT NULL OR parking_slot_id IS NOT NULL)');

            foreach (['parking_slots', 'parking_rentals'] as $tbl) {
                DB::statement(sprintf('ALTER TABLE public."%s" ENABLE ROW LEVEL SECURITY', $tbl));
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE ledger_transactions DROP CONSTRAINT IF EXISTS ledger_owner_target_chk');
            DB::statement('DROP INDEX IF EXISTS ledger_property_month_active_idx');
            DB::statement('ALTER TABLE ledger_transactions ALTER COLUMN unit_id SET NOT NULL');
        }

        Schema::table('ledger_transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('property_id');
            $table->dropConstrainedForeignId('parking_slot_id');
        });

        Schema::dropIfExists('parking_rentals');
        Schema::dropIfExists('parking_slots');
    }
};