<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AdminUserSuspensionService
{
    public function __construct(private AuditLogger $auditLogger) {}

    public function suspend(User $actor, User $user, string $duration, ?string $reason = null): User
    {
        return DB::transaction(function () use ($actor, $user, $duration, $reason): User {
            $endsAt = $this->resolveSuspensionEndsAt($duration);

            $user->update([
                'suspended_at' => now(),
                'suspension_reason' => $reason,
                'suspension_ends_at' => $endsAt,
            ]);

            // Revoke all existing tokens so the user is immediately logged out
            $user->tokens()->delete();

            $this->auditLogger->record($actor, 'user.suspend', $user, [
                'duration' => $duration,
                'reason' => $reason,
                'suspension_ends_at' => $endsAt?->toIso8601String(),
            ]);

            return $user->fresh();
        });
    }

    public function unsuspend(User $actor, User $user): User
    {
        return DB::transaction(function () use ($actor, $user): User {
            $user->update([
                'suspended_at' => null,
                'suspension_reason' => null,
                'suspension_ends_at' => null,
            ]);

            $this->auditLogger->record($actor, 'user.unsuspend', $user);

            return $user->fresh();
        });
    }

    private function resolveSuspensionEndsAt(string $duration): ?CarbonInterface
    {
        return match ($duration) {
            '1_day' => now()->addDay(),
            '1_week' => now()->addWeek(),
            '1_month' => now()->addMonthNoOverflow(),
            '3_months' => now()->addMonthsNoOverflow(3),
            'permanent' => null,
            default => throw new InvalidArgumentException("Unsupported suspension duration [{$duration}]."),
        };
    }
}
