<?php

namespace App\Services\Auth;

use App\Models\OrganizerGrant;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class OrganizerGrantService
{
    /**
     * Revoke a grant (admin action, PRD-04). Sets status revoked and removes the organizer
     * role. A revoked organizer must be reinstated by an admin (PRD-06) — they cannot
     * self-renew.
     */
    public function revoke(OrganizerGrant $grant): OrganizerGrant
    {
        return DB::transaction(function () use ($grant): OrganizerGrant {
            $grant->status = OrganizerGrant::STATUS_REVOKED;
            $grant->save();

            $this->syncOrganizerRole($grant, attach: false);

            return $grant->fresh(['user', 'sourceRequest']);
        });
    }

    /**
     * Reactivate an inactive/revoked grant (admin action, PRD-04). Restores the organizer
     * role, sets status active, and refreshes the validity window.
     */
    public function reactivate(OrganizerGrant $grant, ?string $validUntil = null): OrganizerGrant
    {
        return DB::transaction(function () use ($grant, $validUntil): OrganizerGrant {
            $grant->status = OrganizerGrant::STATUS_ACTIVE;
            $grant->valid_until = $validUntil ?? now()->addDays(365)->toDateString();
            $grant->last_renewed_at = now();
            $grant->save();

            $this->syncOrganizerRole($grant, attach: true);

            return $grant->fresh(['user', 'sourceRequest']);
        });
    }

    /**
     * Adjust validity and/or the free-creation allotment without changing status or role
     * (admin action, PRD-04). Status transitions go through revoke/reactivate so the role
     * always stays in sync.
     *
     * @param  array{valid_until?: string|null, free_tournament_creations_remaining?: int}  $attributes
     */
    public function adjust(OrganizerGrant $grant, array $attributes): OrganizerGrant
    {
        if (array_key_exists('valid_until', $attributes)) {
            $grant->valid_until = $attributes['valid_until'];
        }

        if (array_key_exists('free_tournament_creations_remaining', $attributes)) {
            $grant->free_tournament_creations_remaining = max(0, (int) $attributes['free_tournament_creations_remaining']);
        }

        $grant->save();

        return $grant->fresh(['user', 'sourceRequest']);
    }

    private function syncOrganizerRole(OrganizerGrant $grant, bool $attach): void
    {
        $organizerRole = Role::query()
            ->where('name', 'organizer')
            ->where('guard_name', 'sanctum')
            ->first();

        $user = $grant->user()->first();

        if ($organizerRole === null || $user === null) {
            return;
        }

        if ($attach) {
            $user->assignRole($organizerRole);
        } else {
            $user->removeRole($organizerRole);
        }
    }
}
