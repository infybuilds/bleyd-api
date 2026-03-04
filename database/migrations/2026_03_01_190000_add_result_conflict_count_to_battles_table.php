<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('battles') || Schema::hasColumn('battles', 'result_conflict_count')) {
            return;
        }

        Schema::table('battles', function (Blueprint $table): void {
            $table->unsignedInteger('result_conflict_count')
                ->default(0)
                ->after('challenger_validated');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('battles') || ! Schema::hasColumn('battles', 'result_conflict_count')) {
            return;
        }

        Schema::table('battles', function (Blueprint $table): void {
            $table->dropColumn('result_conflict_count');
        });
    }
};
