<?php

namespace App\Services\Admin;

use App\Models\User;
use Carbon\CarbonInterface;
use InvalidArgumentException;

class AdminUserSuspensionService
{
    public function suspend(User $user, string $duration, ?string $reason = null): User
    {
        $user->update([
            'suspended_at' => now(),
            'suspension_reason' => $reason,
            'suspension_ends_at' => $this->resolveSuspensionEndsAt($duration),
        ]);

        // Revoke all existing tokens so the user is immediately logged out
        $user->tokens()->delete();

        return $user->fresh();
    }

    public function unsuspend(User $user): User
    {
        $user->update([
            'suspended_at' => null,
            'suspension_reason' => null,
            'suspension_ends_at' => null,
        ]);

        return $user->fresh();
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
