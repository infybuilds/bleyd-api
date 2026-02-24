<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTournamentRequestsTable([
                'for_verification',
                'approved',
                'declined',
                'expired',
                'cancelled',
            ]);

            return;
        }

        DB::statement(
            "ALTER TABLE tournament_requests MODIFY status ENUM('for_verification','approved','declined','expired','cancelled') NOT NULL DEFAULT 'for_verification'"
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::table('tournament_requests')
                ->where('status', 'cancelled')
                ->update(['status' => 'declined']);

            $this->rebuildSqliteTournamentRequestsTable([
                'for_verification',
                'approved',
                'declined',
                'expired',
            ]);

            return;
        }

        DB::table('tournament_requests')
            ->where('status', 'cancelled')
            ->update(['status' => 'declined']);

        DB::statement(
            "ALTER TABLE tournament_requests MODIFY status ENUM('for_verification','approved','declined','expired') NOT NULL DEFAULT 'for_verification'"
        );
    }

    /**
     * @param array<int, string> $statuses
     */
    private function rebuildSqliteTournamentRequestsTable(array $statuses): void
    {
        $quoted = implode(',', array_map(
            static fn (string $status): string => "'{$status}'",
            $statuses
        ));

        DB::statement('PRAGMA foreign_keys = OFF');

        DB::statement(
            "CREATE TABLE tournament_requests_tmp (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                requester_user_id INTEGER NOT NULL,
                status VARCHAR NOT NULL DEFAULT 'for_verification' CHECK (status IN ({$quoted})),
                expires_on DATE NULL,
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                FOREIGN KEY (requester_user_id) REFERENCES users (id) ON DELETE CASCADE
            )"
        );

        DB::statement(
            'INSERT INTO tournament_requests_tmp (id, requester_user_id, status, expires_on, created_at, updated_at)
             SELECT id, requester_user_id, status, expires_on, created_at, updated_at FROM tournament_requests'
        );

        DB::statement('DROP TABLE tournament_requests');
        DB::statement('ALTER TABLE tournament_requests_tmp RENAME TO tournament_requests');
        DB::statement(
            'CREATE INDEX tournament_requests_requester_status_idx ON tournament_requests (requester_user_id, status)'
        );

        DB::statement('PRAGMA foreign_keys = ON');
    }
};
