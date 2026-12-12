<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->date('audit_month');
            $table->enum('status', ['draft', 'approved', 'sent'])->default('draft');
            $table->foreignId('partner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('partner_share_percent', 5, 2)->nullable();
            $table->unsignedInteger('check_ins')->default(0);
            $table->unsignedInteger('nights')->default(0);
            $table->decimal('gross_income', 12, 2)->default(0);
            $table->decimal('total_expenses', 12, 2)->default(0);
            $table->decimal('net_profit', 12, 2)->default(0);
            $table->decimal('partner_share', 12, 2)->nullable();
            $table->decimal('km_share', 12, 2)->nullable();
            $table->decimal('remittance', 12, 2)->nullable();
            $table->jsonb('breakdown')->nullable();
            $table->string('pdf_path')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('send_error')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->string('reopen_reason')->nullable();
            $table->timestamps();

            $table->unique(['unit_id', 'audit_month']);
            $table->index(['audit_month', 'status']);
        });

        DB::statement('ALTER TABLE unit_statements ADD CONSTRAINT unit_statements_month_first_chk CHECK (EXTRACT(DAY FROM audit_month) = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_statements');
    }
};