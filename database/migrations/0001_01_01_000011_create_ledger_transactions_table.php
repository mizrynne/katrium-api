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
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->foreignId('category_id')->constrained('transaction_categories')->restrictOnDelete();
            $table->enum('type', ['income', 'expense']);
            $table->enum('treatment', ['operating', 'owner_settlement'])->default('operating');
            $table->enum('origin', ['manual', 'booking', 'rule', 'adjustment'])->default('manual');
            $table->string('channel', 30)->nullable()->comment('direct, airbnb, … copied from the booking; free text for manual rows');
            $table->string('source_key', 120)->nullable()->unique();
            $table->text('description')->nullable();
            $table->decimal('unit_amount', 12, 2);
            $table->decimal('quantity', 8, 2)->default(1);
            $table->decimal('amount', 12, 2);
            $table->date('transaction_date');
            $table->date('audit_month');
            $table->date('adjusts_audit_month')->nullable();
            $table->boolean('is_overridden')->default(false);
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->jsonb('meta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('booking_id');
            $table->index(['category_id', 'audit_month']);
        });

        DB::statement('CREATE INDEX ledger_unit_month_active_idx ON ledger_transactions (unit_id, audit_month) WHERE voided_at IS NULL');
        DB::statement('ALTER TABLE ledger_transactions ADD CONSTRAINT ledger_audit_month_first_chk CHECK (EXTRACT(DAY FROM audit_month) = 1)');
        DB::statement("ALTER TABLE ledger_transactions ADD CONSTRAINT ledger_adjusts_month_chk CHECK (adjusts_audit_month IS NULL OR (origin = 'adjustment' AND EXTRACT(DAY FROM adjusts_audit_month) = 1))");
        DB::statement("ALTER TABLE ledger_transactions ADD CONSTRAINT ledger_amount_sign_chk CHECK (origin IN ('adjustment', 'rule') OR amount >= 0)");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_transactions');
    }
};
