<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('child_profiles', function (Blueprint $table) {
            $table->foreignId('graduated_to_user_id')
                ->nullable()
                ->after('profile_image_path')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('graduated_at')->nullable()->after('graduated_to_user_id');

            $table->index(['parent_user_id', 'graduated_at'], 'child_profiles_parent_graduated_idx');
        });
    }

    public function down(): void
    {
        Schema::table('child_profiles', function (Blueprint $table) {
            $table->dropIndex('child_profiles_parent_graduated_idx');
            $table->dropConstrainedForeignId('graduated_to_user_id');
            $table->dropColumn('graduated_at');
        });
    }
};
