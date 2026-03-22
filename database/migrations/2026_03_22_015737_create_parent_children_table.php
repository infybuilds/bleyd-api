<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parent_children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('child_user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('status', ['pending', 'active', 'removed'])->default('pending');
            $table->dateTime('linked_at')->nullable();
            $table->string('invite_token', 64)->nullable()->unique();
            $table->dateTime('invite_expires_at')->nullable();
            $table->enum('initiated_by', ['parent', 'child']);
            $table->timestamps();

            $table->unique(['parent_user_id', 'child_user_id']);
            $table->index('child_user_id');
            $table->index('invite_token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parent_children');
    }
};
