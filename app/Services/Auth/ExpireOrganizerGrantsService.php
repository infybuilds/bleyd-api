<?php

namespace App\Services\Auth;

use App\Models\OrganizerGrant;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class ExpireOrganizerGrantsService
{
    /**
     * Downgrade organizers whose grant has lapsed (PRD-05): mark the grant inactive and
     * remove the `organizer` role so the account behaves as a normal player. Tournament
     * data is retained; renewal (PRD-06) reactivates the grant and re-grants the role.
     *
     * @return int the number of grants downgraded
     */
    public function execute(): int
    {
        $today = now()->startOfDay();
        $downgraded = 0;

        // Resolve the sanctum-guard role object once (roles are assigned on the sanctum
        // guard, so a bare name would risk a guard mismatch on removeRole).
        $organizerRole = Role::query()
            ->where('name', 'organizer')
            ->where('guard_name', 'sanctum')
            ->first();

        OrganizerGrant::query()
            ->where('status', OrganizerGrant::STATUS_ACTIVE)
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '<', $today->toDateString())
            ->with('user')
            ->each(function (OrganizerGrant $grant) use (&$downgraded, $organizerRole): void {
                DB::transaction(function () use ($grant, &$downgraded, $organizerRole): void {
                    $grant->status = OrganizerGrant::STATUS_INACTIVE;
                    $grant->save();

                    if ($organizerRole !== null) {
                        $grant->user?->removeRole($organizerRole);
                    }

                    $downgraded++;
                });
            });

        return $downgraded;
    }
}
