<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('battles')) {
            return;
        }

        if (Schema::hasColumn('battles', 'status')) {
            $driver = DB::getDriverName();

            if ($driver === 'mysql') {
                // Transitional enum so legacy "decline" values can be rewritten safely.
                DB::statement(
                    "ALTER TABLE battles MODIFY COLUMN status ENUM('pending','ready','ongoing','finalizing','game_over','decline','declined','invalid','cancelled','reported') NOT NULL DEFAULT 'pending'"
                );
            }

            DB::table('battles')
                ->where('status', 'decline')
                ->update(['status' => 'declined']);

            if (Schema::hasColumn('battles', 'declined')) {
                DB::table('battles')
                    ->where('declined', true)
                    ->update(['status' => 'declined']);
            }

            if (Schema::hasColumn('battles', 'cancelled')) {
                DB::table('battles')
                    ->where('cancelled', true)
                    ->update(['status' => 'cancelled']);
            }

            if ($driver === 'mysql') {
                DB::statement(
                    "ALTER TABLE battles MODIFY COLUMN status ENUM('pending','ready','ongoing','finalizing','game_over','declined','invalid','cancelled','reported') NOT NULL DEFAULT 'pending'"
                );
            }
        }

        Schema::table('battles', function (Blueprint $table): void {
            if (Schema::hasColumn('battles', 'declined')) {
                $table->dropColumn('declined');
            }

            if (Schema::hasColumn('battles', 'cancelled')) {
                $table->dropColumn('cancelled');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('battles')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            DB::statement(
                "ALTER TABLE battles MODIFY COLUMN status ENUM('pending','ready','ongoing','finalizing','game_over','decline','declined','invalid','cancelled','reported') NOT NULL DEFAULT 'pending'"
            );
        }

        Schema::table('battles', function (Blueprint $table): void {
            if (! Schema::hasColumn('battles', 'declined')) {
                $table->boolean('declined')->default(false)->after('score');
            }

            if (! Schema::hasColumn('battles', 'cancelled')) {
                $table->boolean('cancelled')->default(false)->after('declined');
            }
        });

        DB::table('battles')
            ->where('status', 'declined')
            ->update([
                'status' => 'decline',
                'declined' => true,
            ]);

        DB::table('battles')
            ->where('status', 'cancelled')
            ->update(['cancelled' => true]);

        if ($driver === 'mysql') {
            DB::statement(
                "ALTER TABLE battles MODIFY COLUMN status ENUM('pending','ready','ongoing','finalizing','game_over','decline','invalid','cancelled','reported') NOT NULL DEFAULT 'pending'"
            );
        }
    }
};
