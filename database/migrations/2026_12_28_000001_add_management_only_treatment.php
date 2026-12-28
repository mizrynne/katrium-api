<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NEW_CATEGORIES = [
        ['slug' => 'early-check-in', 'name' => 'Early Check-In Fee', 'type' => 'income', 'treatment' => 'operating', 'statement_line' => 'extras', 'sort_order' => 200],
        ['slug' => 'late-checkout', 'name' => 'Late Check-Out Fee', 'type' => 'income', 'treatment' => 'operating', 'statement_line' => 'extras', 'sort_order' => 210],
        ['slug' => 'extra-towels', 'name' => 'Extra Towels', 'type' => 'income', 'treatment' => 'management_only', 'statement_line' => 'km_extras', 'sort_order' => 220],
        ['slug' => 'extra-guest-kits', 'name' => 'Extra Guest Kits', 'type' => 'income', 'treatment' => 'management_only', 'statement_line' => 'km_extras', 'sort_order' => 230],
        ['slug' => 'extra-amenities', 'name' => 'Extra Amenities', 'type' => 'income', 'treatment' => 'management_only', 'statement_line' => 'km_extras', 'sort_order' => 240],
        ['slug' => 'birthday-setup', 'name' => 'Birthday / Event Setup', 'type' => 'income', 'treatment' => 'management_only', 'statement_line' => 'km_extras', 'sort_order' => 250],
        ['slug' => 'extra-towels-cost', 'name' => 'Extra Towels (KM Cost)', 'type' => 'expense', 'treatment' => 'management_only', 'statement_line' => 'km_extras_cost', 'sort_order' => 260],
        ['slug' => 'extra-guest-kits-cost', 'name' => 'Extra Guest Kits (KM Cost)', 'type' => 'expense', 'treatment' => 'management_only', 'statement_line' => 'km_extras_cost', 'sort_order' => 270],
        ['slug' => 'extra-amenities-cost', 'name' => 'Extra Amenities (KM Cost)', 'type' => 'expense', 'treatment' => 'management_only', 'statement_line' => 'km_extras_cost', 'sort_order' => 280],
        ['slug' => 'birthday-setup-cost', 'name' => 'Birthday / Event Setup (KM Cost)', 'type' => 'expense', 'treatment' => 'management_only', 'statement_line' => 'km_extras_cost', 'sort_order' => 290],
    ];

    public function up(): void
    {
        $this->replaceTreatmentCheck('transaction_categories', ['operating', 'owner_settlement', 'management_only']);
        $this->replaceTreatmentCheck('ledger_transactions', ['operating', 'owner_settlement', 'management_only']);

        $now = now();

        if (DB::table('transaction_categories')->where('slug', 'pet-fee')->exists()) {
            DB::table('transaction_categories')
                ->where('slug', 'pet-fee')
                ->update([
                    'treatment' => 'management_only',
                    'is_system_locked' => true,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('transaction_categories')->insert([
                'slug' => 'pet-fee',
                'name' => 'Pet fees',
                'type' => 'income',
                'treatment' => 'management_only',
                'statement_line' => 'pet_fees',
                'owner_addback' => false,
                'requires_monthly_entry' => false,
                'is_system_locked' => true,
                'is_active' => true,
                'sort_order' => 35,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Clarify default welcome treats so encoders don't confuse it with paid KM extras.
        DB::table('transaction_categories')
            ->where('slug', 'guest-treats')
            ->where('name', 'Guest Treats and Amenities')
            ->update([
                'name' => 'Guest Treats & Welcome Amenities (Default)',
                'updated_at' => $now,
            ]);

        foreach (self::NEW_CATEGORIES as $row) {
            DB::table('transaction_categories')->insertOrIgnore($row + [
                'owner_addback' => false,
                'requires_monthly_entry' => false,
                'is_system_locked' => false,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $newSlugs = array_column(self::NEW_CATEGORIES, 'slug');

        foreach ($newSlugs as $slug) {
            $id = DB::table('transaction_categories')->where('slug', $slug)->value('id');

            if ($id === null) {
                continue;
            }

            $inUse = DB::table('ledger_transactions')->where('category_id', $id)->exists()
                || DB::table('financial_rules')->where('category_id', $id)->exists();

            if (! $inUse) {
                DB::table('transaction_categories')->where('id', $id)->delete();
            }
        }

        DB::table('transaction_categories')
            ->where('slug', 'pet-fee')
            ->update(['treatment' => 'operating', 'updated_at' => now()]);

        DB::table('transaction_categories')
            ->where('slug', 'guest-treats')
            ->where('name', 'Guest Treats & Welcome Amenities (Default)')
            ->update(['name' => 'Guest Treats and Amenities', 'updated_at' => now()]);

        $this->replaceTreatmentCheck('ledger_transactions', ['operating', 'owner_settlement']);
        $this->replaceTreatmentCheck('transaction_categories', ['operating', 'owner_settlement']);
    }

    /** @param list<string> $allowed */
    private function replaceTreatmentCheck(string $table, array $allowed): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $quoted = implode(', ', array_map(fn (string $v) => "'{$v}'", $allowed));

        DB::statement("
            DO \$\$
            DECLARE
                r RECORD;
            BEGIN
                FOR r IN
                    SELECT c.conname
                    FROM pg_constraint c
                    JOIN pg_class t ON t.oid = c.conrelid
                    JOIN pg_namespace n ON n.oid = t.relnamespace
                    WHERE n.nspname = 'public'
                      AND t.relname = '{$table}'
                      AND c.contype = 'c'
                      AND pg_get_constraintdef(c.oid) ILIKE '%treatment%'
                LOOP
                    EXECUTE format('ALTER TABLE public.{$table} DROP CONSTRAINT %I', r.conname);
                END LOOP;
            END \$\$;
        ");

        DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_treatment_check CHECK (treatment IN ({$quoted}))");
    }
};