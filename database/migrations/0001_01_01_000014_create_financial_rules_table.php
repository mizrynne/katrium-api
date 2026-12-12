<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('transaction_categories')->restrictOnDelete();
            $table->enum('scope', ['global', 'property', 'unit']);
            $table->foreignId('property_id')->nullable()->constrained('properties')->cascadeOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('units')->cascadeOnDelete();
            $table->enum('rule_type', ['flat_per_booking', 'flat_per_night', 'flat_monthly', 'percent_of_revenue']);
            $table->decimal('amount', 12, 2)->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('monthly_cap', 12, 2)->nullable();
            $table->string('label', 60)->nullable()->comment('Printed next to the line, e.g. Globe, SFELAPCO');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::statement("ALTER TABLE financial_rules ADD CONSTRAINT financial_rules_scope_chk CHECK (
            (scope = 'global'   AND property_id IS NULL     AND unit_id IS NULL) OR
            (scope = 'property' AND property_id IS NOT NULL AND unit_id IS NULL) OR
            (scope = 'unit'     AND unit_id IS NOT NULL     AND property_id IS NULL))");
        DB::statement("ALTER TABLE financial_rules ADD CONSTRAINT financial_rules_value_chk CHECK (
            (rule_type = 'percent_of_revenue' AND percent IS NOT NULL AND amount IS NULL) OR
            (rule_type <> 'percent_of_revenue' AND amount IS NOT NULL AND percent IS NULL))");
        DB::statement("ALTER TABLE financial_rules ADD CONSTRAINT financial_rules_cap_chk CHECK (monthly_cap IS NULL OR rule_type = 'flat_per_night')");
        DB::statement('ALTER TABLE financial_rules ADD CONSTRAINT financial_rules_percent_chk CHECK (percent IS NULL OR percent BETWEEN 0 AND 100)');

        // One rule per category per level.
        DB::statement("CREATE UNIQUE INDEX financial_rules_global_uq ON financial_rules (category_id) WHERE scope = 'global'");
        DB::statement("CREATE UNIQUE INDEX financial_rules_property_uq ON financial_rules (category_id, property_id) WHERE scope = 'property'");
        DB::statement("CREATE UNIQUE INDEX financial_rules_unit_uq ON financial_rules (category_id, unit_id) WHERE scope = 'unit'");
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_rules');
    }
};