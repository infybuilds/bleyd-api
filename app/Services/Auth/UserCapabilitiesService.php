<?php

namespace App\Services\Auth;

use App\Models\TournamentRequest;
use App\Models\User;

class UserCapabilitiesService
{
    public function canCreateTournament(User $user): bool
    {
        if ($user->hasAnyRole(['admin', 'moderator'])) {
            return false;
        }

        if (! $user->hasRole('organizer')) {
            return false;
        }

        return $this->hasActiveOrganizerGrant($user);
    }

    public function isOrganizerRequestRoleEligible(User $user): bool
    {
        return ! $user->hasAnyRole(['admin', 'moderator', 'organizer']);
    }

    public function hasPendingOrganizerRequest(User $user): bool
    {
        return TournamentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('status', 'for_verification')
            ->exists();
    }

    public function canRequestOrganizer(User $user): bool
    {
        return $this->isOrganizerRequestRoleEligible($user)
            && ! $this->hasPendingOrganizerRequest($user);
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(User $user): array
    {
        $hasPendingOrganizerRequest = $this->hasPendingOrganizerRequest($user);
        $isOrganizerRequestRoleEligible = $this->isOrganizerRequestRoleEligible($user);
        $canAccessAdminPanel = $user->hasRole('admin');

        return [
            'can_access_admin_panel' => $canAccessAdminPanel,
            'can_access_member_surface' => ! $canAccessAdminPanel,
            'can_create_tournament' => $this->canCreateTournament($user),
            'can_request_organizer' => $isOrganizerRequestRoleEligible && ! $hasPendingOrganizerRequest,
            'has_pending_organizer_request' => $hasPendingOrganizerRequest,
        ];
    }

    private function hasActiveOrganizerGrant(User $user): bool
    {
        $grant = $user->organizerGrant()->first();
        $today = now()->startOfDay();

        return $grant !== null
            && $grant->status === 'active'
            && $grant->valid_until !== null
            && $grant->valid_until->gte($today);
    }
}
