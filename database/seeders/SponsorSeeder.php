<?php

namespace Database\Seeders;

use App\Models\Sponsor;
use Illuminate\Database\Seeder;

class SponsorSeeder extends Seeder
{
    public function run(): void
    {
        Sponsor::factory()
            ->count(4)
            ->sequence(
                ['status' => 'active'],
                ['status' => 'active'],
                ['status' => 'active'],
                ['status' => 'inactive'],
            )
            ->create();
    }
}
