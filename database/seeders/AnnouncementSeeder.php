<?php

namespace Database\Seeders;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Seeder;

class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::role('admin')->first();

        if (! $admin) {
            return;
        }

        Announcement::factory()
            ->count(5)
            ->recycle($admin)
            ->sequence(
                ['status' => 'active'],
                ['status' => 'active'],
                ['status' => 'active'],
                ['status' => 'inactive'],
                ['status' => 'active', 'expires_at' => now()->subDay()],
            )
            ->create(['author_user_id' => $admin->id]);
    }
}
