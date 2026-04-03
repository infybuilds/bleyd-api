<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournament_swiss_settings', function (Blueprint $table): void {
            $table->unsignedInteger('initial_total_rounds')
                ->nullable()
                ->after('total_rounds');
        });

        DB::table('tournament_swiss_settings')
            ->whereNotNull('total_rounds')
            ->update([
                'initial_total_rounds' => DB::raw('total_rounds'),
            ]);
    }

    public function down(): void
    {
        Schema::table('tournament_swiss_settings', function (Blueprint $table): void {
            $table->dropColumn('initial_total_rounds');
        });
    }
};
