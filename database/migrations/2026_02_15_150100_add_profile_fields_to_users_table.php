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
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'first_name')) {
                $table->string('first_name')->default('');
            }

            if (! Schema::hasColumn('users', 'last_name')) {
                $table->string('last_name')->default('');
            }

            if (! Schema::hasColumn('users', 'gender')) {
                $table->enum('gender', ['male', 'female', 'do_not_specify'])->default('do_not_specify');
            }
        });

        DB::table('users')
            ->select(['id', 'name', 'first_name', 'last_name'])
            ->orderBy('id')
            ->chunkById(500, function ($users): void {
                foreach ($users as $user) {
                    $firstName = trim((string) $user->first_name);
                    $lastName = trim((string) $user->last_name);

                    if ($firstName !== '' || $lastName !== '') {
                        continue;
                    }

                    $name = trim((string) $user->name);
                    $parts = $name === '' ? [] : (preg_split('/\s+/', $name) ?: []);
                    $resolvedFirstName = array_shift($parts) ?? '';
                    $resolvedLastName = implode(' ', $parts);

                    DB::table('users')
                        ->where('id', $user->id)
                        ->update([
                            'first_name' => $resolvedFirstName,
                            'last_name' => $resolvedLastName,
                        ]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'gender')) {
                $table->dropColumn('gender');
            }

            if (Schema::hasColumn('users', 'last_name')) {
                $table->dropColumn('last_name');
            }

            if (Schema::hasColumn('users', 'first_name')) {
                $table->dropColumn('first_name');
            }
        });
    }
};
