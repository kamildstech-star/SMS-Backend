<?php

namespace Database\Seeders;

use App\Domain\Access\AccessCatalog;
use Illuminate\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        AccessCatalog::initialize();
    }
}
