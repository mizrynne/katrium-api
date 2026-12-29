<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('unit_number', 20)->comment('Room part of the code, e.g. 201');
            $table->string('code', 30)->unique()->comment('{property.code}-{unit_number}, e.g. AZNP-201');
            $table->string('owner_code', 6)->default('KM')->comment('KM = business-owned, otherwise partner initials');
            $table->decimal('base_rate', 10, 2)->default(2000)->comment('Nightly rate for direct bookings (Airbnb/Beds24 stays keep the channel price)');
            $table->unsignedSmallInteger('base_pax')->nullable()->comment('Guests included in base_rate; NULL = pricing not configured');
            $table->decimal('extra_pax_rate', 10, 2)->nullable()->comment('Per night, per guest over base_pax; 0 = no surcharge; NULL = not configured');
            $table->unsignedSmallInteger('infant_capacity')->default(0)->comment('Infants under 2: free, outside base_pax');
            $table->boolean('allows_pets')->default(false);
            $table->unsignedSmallInteger('pet_capacity')->default(0);
            $table->decimal('pet_rate', 10, 2)->nullable();
            $table->enum('pet_fee_type', ['flat_per_booking', 'flat_per_night', 'flat_per_pet', 'per_pet_per_night'])->nullable();
            $table->decimal('partner_share_percent', 5, 2)->default(70.00);
            $table->foreignId('parent_id')->nullable()->constrained('units')->nullOnDelete();
            $table->foreignId('property_id')->after('id')->constrained('properties')->cascadeOnDelete();
            $table->string('beds24_room_id')->nullable()->index();
            $table->integer('qty')->default(1);
            $table->integer('capacity')->default(1);
            $table->integer('max_adults')->nullable();
            $table->integer('max_children')->nullable(); 
            $table->boolean('is_active')->default(true);
            $table->foreignId('partner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'property_id'], 'units_active_property_idx');
            $table->index('partner_id', 'units_partner_idx');
            $table->unique(['property_id', 'unit_number'], 'units_property_number_unique');
        });

        DB::statement('ALTER TABLE units ADD CONSTRAINT units_partner_share_percent_chk CHECK (partner_share_percent BETWEEN 0 AND 100)');
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_base_rate_chk CHECK (base_rate >= 0)');
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_pricing_pair_chk CHECK ((base_pax IS NULL) = (extra_pax_rate IS NULL))');
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_pricing_values_chk CHECK ((base_pax IS NULL OR base_pax >= 1) AND (extra_pax_rate IS NULL OR extra_pax_rate >= 0) AND (pet_rate IS NULL OR pet_rate >= 0))');
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_pets_chk CHECK (allows_pets = false OR (pet_capacity >= 1 AND pet_rate IS NOT NULL AND pet_fee_type IS NOT NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
