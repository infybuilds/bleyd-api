<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('battles') || ! Schema::hasColumn('battles', 'status')) {
            return;
        }

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement(
            "ALTER TABLE battles MODIFY COLUMN status ENUM('pending','ready','ongoing','finalizing','game_over','declined','invalid','cancelled','reported') NOT NULL DEFAULT 'pending'"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('battles') || ! Schema::hasColumn('battles', 'status')) {
            return;
        }

        DB::table('battles')
            ->where('status', 'ready')
            ->update(['status' => 'pending']);

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement(
            "ALTER TABLE battles MODIFY COLUMN status ENUM('pending','ongoing','finalizing','game_over','declined','invalid','cancelled','reported') NOT NULL DEFAULT 'pending'"
        );
    }
};
