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
        Schema::create('transaction_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->enum('type', ['income', 'expense']);
            $table->enum('treatment', ['operating', 'owner_settlement'])->default('operating');
            $table->string('statement_line', 40)->comment('Groups categories into the printed statement lines');
            $table->boolean('owner_addback')->default(false)->comment('Added back to the owner in the remittance (prorated dues)');
            $table->boolean('requires_monthly_entry')->default(false)->comment('Statement cannot be approved without a row (electric, water)');
            $table->boolean('is_system_locked')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transaction_categories');
    }
};
