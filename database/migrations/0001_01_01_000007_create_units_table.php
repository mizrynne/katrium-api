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
            $table->decimal('base_rate', 10, 2)->nullable();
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
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
