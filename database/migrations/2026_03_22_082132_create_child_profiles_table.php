<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('child_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('blader_name')->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('gender', 32);
            $table->date('birthday');
            $table->timestamps();

            $table->index(['parent_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('child_profiles');
    }
};
