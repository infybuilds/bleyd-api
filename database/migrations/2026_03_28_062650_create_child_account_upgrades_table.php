<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('child_account_upgrades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('child_profile_id')->constrained('child_profiles')->cascadeOnDelete();
            $table->foreignId('parent_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('email');
            $table->string('token_hash', 64)->unique();
            $table->string('status', 24)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['child_profile_id', 'status'], 'child_account_upgrades_child_status_idx');
            $table->index(['email', 'status'], 'child_account_upgrades_email_status_idx');
            $table->index(['status', 'expires_at'], 'child_account_upgrades_status_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('child_account_upgrades');
    }
};
