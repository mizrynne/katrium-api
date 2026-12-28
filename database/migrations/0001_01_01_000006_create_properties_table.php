<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('beds24_id')->nullable()->unique()->index();
            $table->string('code', 6)->unique()->comment('Readable property ID, e.g. AZNP');
            $table->string('name');
            $table->decimal('base_rate', 10, 2)->nullable()->comment('Default nightly rate for units without their own');
            $table->string('currency', 3)->default('PHP')->comment('ISO 4217 Currency Code');
            $table->string('timezone')->nullable()->comment('e.g., Asia/Manila');
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('zip')->nullable();
            $table->string('country', 2)->nullable()->comment('ISO 3166-1 alpha-2 Code');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->time('check_in_time')->nullable();
            $table->time('check_out_time')->nullable();
            $table->boolean('allows_parking')->default(false)->comment('The property has its own parking');
            $table->boolean('has_parking_outside')->default(false)->comment('Parking is available outside the property');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('properties');
    }
};
