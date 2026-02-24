<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('organizer_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('source_request_id')->nullable()->constrained('tournament_requests')->nullOnDelete();
            $table->enum('status', ['active', 'inactive', 'revoked'])->default('active');
            $table->date('valid_until');
            $table->dateTime('last_renewed_at')->nullable();
            $table->timestamps();

            $table->unique('user_id', 'organizer_grants_user_unique');
            $table->index(['status', 'valid_until'], 'organizer_grants_status_valid_until_idx');
            $table->index('source_request_id', 'organizer_grants_source_request_idx');
        });

        $organizerRoleIds = DB::table('roles')
            ->where('name', 'organizer')
            ->where('guard_name', 'sanctum')
            ->pluck('id');

        if ($organizerRoleIds->isEmpty()) {
            return;
        }

        $organizerUserIds = DB::table('model_has_roles')
            ->whereIn('role_id', $organizerRoleIds->all())
            ->where('model_type', User::class)
            ->pluck('model_id')
            ->unique()
            ->values();

        $now = now();
        $defaultValidUntil = $now->copy()->addDays(365)->toDateString();

        foreach ($organizerUserIds as $userId) {
            $approvedRequest = DB::table('tournament_requests')
                ->where('requester_user_id', (int) $userId)
                ->where('status', 'approved')
                ->orderByDesc('id')
                ->first(['id', 'expires_on']);

            $validUntil = $approvedRequest && $approvedRequest->expires_on
                ? Carbon::parse((string) $approvedRequest->expires_on)->toDateString()
                : $defaultValidUntil;

            DB::table('organizer_grants')->updateOrInsert(
                ['user_id' => (int) $userId],
                [
                    'source_request_id' => $approvedRequest ? (int) $approvedRequest->id : null,
                    'status' => 'active',
                    'valid_until' => $validUntil,
                    'last_renewed_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('organizer_grants');
    }
};

