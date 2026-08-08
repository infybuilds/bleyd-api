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
        Schema::table('tournaments', function (Blueprint $table) {
            $table->enum('visibility', ['public', 'private'])
                ->default('public')
                ->after('status');
            $table->index(['visibility', 'status', 'starts_at'], 'tournaments_visibility_status_starts_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropIndex('tournaments_visibility_status_starts_idx');
            $table->dropColumn('visibility');
        });
    }
};
