<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parent_requests', function (Blueprint $table): void {
            $table->string('id_front_image')->nullable();
            $table->string('id_back_image')->nullable();
        });

        Schema::table('tournament_requests', function (Blueprint $table): void {
            $table->string('id_front_image')->nullable();
            $table->string('id_back_image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tournament_requests', function (Blueprint $table): void {
            $table->dropColumn(['id_front_image', 'id_back_image']);
        });

        Schema::table('parent_requests', function (Blueprint $table): void {
            $table->dropColumn(['id_front_image', 'id_back_image']);
        });
    }
};
