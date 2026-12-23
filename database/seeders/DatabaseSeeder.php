<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            TransactionCategoriesSeeder::class,
            Barbados1004ASeeder::class,
            Barbados1105ASeeder::class,
        ]);
    }
}
