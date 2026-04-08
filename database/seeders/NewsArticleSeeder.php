<?php

namespace Database\Seeders;

use App\Models\NewsArticle;
use App\Models\User;
use Illuminate\Database\Seeder;

class NewsArticleSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::role('admin')->first();

        if (! $admin) {
            return;
        }

        NewsArticle::factory()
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
