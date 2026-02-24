<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table): void {
            $table->string('slug', 120)->nullable()->after('title');
        });

        DB::table('tournaments')
            ->select(['id', 'title'])
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $base = Str::slug((string) $row->title);
                    if ($base === '') {
                        $base = 'tournament';
                    }

                    $candidate = $base;
                    $suffix = 0;
                    while ($this->slugExistsForOtherTournament($candidate, (int) $row->id)) {
                        $suffix++;
                        $candidate = "{$base}-{$suffix}";
                    }

                    DB::table('tournaments')
                        ->where('id', (int) $row->id)
                        ->update(['slug' => $candidate]);
                }
            });

        Schema::table('tournaments', function (Blueprint $table): void {
            $table->unique('slug', 'tournaments_slug_unique');
        });

        Schema::table('tournament_requests', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'tournament_requests_status_created_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tournament_requests', function (Blueprint $table): void {
            $table->dropIndex('tournament_requests_status_created_idx');
        });

        Schema::table('tournaments', function (Blueprint $table): void {
            $table->dropUnique('tournaments_slug_unique');
            $table->dropColumn('slug');
        });
    }

    private function slugExistsForOtherTournament(string $slug, int $currentId): bool
    {
        return DB::table('tournaments')
            ->where('slug', $slug)
            ->where('id', '<>', $currentId)
            ->exists();
    }
};

