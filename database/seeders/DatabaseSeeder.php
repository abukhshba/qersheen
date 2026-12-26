<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(CategorySeeder::class);
        // The owner's real profile + imported history (skipped when QERSHEN_OWNER_EMAIL is unset).
        $this->call(OwnerSeeder::class);
    }
}
