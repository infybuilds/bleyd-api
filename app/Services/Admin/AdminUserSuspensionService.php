<?php

namespace App\Services\Admin;

use App\Models\User;

class AdminUserSuspensionService
{
    public function suspend(User $user, ?string $reason = null): User
    {
        $user->update([
            'suspended_at' => now(),
            'suspension_reason' => $reason,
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
        ]);

        return $user->fresh();
    }
}
