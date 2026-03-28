<?php

namespace App\Services\Auth;

use App\Models\PlayerProfile;
use App\Models\ChildProfile;
use App\Models\ParentRequest;
use App\Models\TournamentRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

class UserCapabilitiesService
{
    public function isChildProfileFeatureAvailable(): bool
    {
        try {
            return Schema::hasTable('child_profiles');
        } catch (QueryException $exception) {
            if ($this->isMissingChildProfilesTableException($exception)) {
                return false;
            }

            throw $exception;
        }
    }

    public function canUseChildProfileFeatures(): bool
    {
        if (! $this->isChildProfileFeatureAvailable()) {
            return false;
        }

        try {
            ChildProfile::query()->select('id')->limit(1)->get();

            return true;
        } catch (QueryException $exception) {
            if ($this->isMissingChildProfilesTableException($exception)) {
                return false;
            }

            throw $exception;
        }
    }

    public function countManagedChildrenFor(User $user): ?int
    {
        if (! $user->hasRole('parent') || ! $this->canUseChildProfileFeatures()) {
            return null;
        }

        try {
            return ChildProfile::query()
                ->where('parent_user_id', $user->id)
                ->whereNull('graduated_at')
                ->count();
        } catch (QueryException $exception) {
            if ($this->isMissingChildProfilesTableException($exception)) {
                return null;
            }

            throw $exception;
        }
    }

    public function canCreateTournament(User $user, ?PlayerProfile $activeProfile = null): bool
    {
        if ($activeProfile?->kind === 'child') {
            return false;
        }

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

    public function canRequestOrganizer(User $user, ?PlayerProfile $activeProfile = null): bool
    {
        if ($activeProfile?->kind === 'child') {
            return false;
        }

        return $this->isOrganizerRequestRoleEligible($user)
            && ! $this->hasPendingOrganizerRequest($user);
    }

    public function isParentRequestRoleEligible(User $user): bool
    {
        return ! $user->hasAnyRole(['admin', 'moderator', 'parent']);
    }

    public function hasPendingParentRequest(User $user): bool
    {
        return ParentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('status', 'for_verification')
            ->exists();
    }

    public function canRequestParent(User $user, ?PlayerProfile $activeProfile = null): bool
    {
        if ($activeProfile?->kind === 'child') {
            return false;
        }

        return $this->isParentRequestRoleEligible($user)
            && ! $this->hasPendingParentRequest($user);
    }

    public function canReviewParentRequests(User $user, ?PlayerProfile $activeProfile = null): bool
    {
        if ($activeProfile?->kind === 'child') {
            return false;
        }

        return $user->hasAnyRole(['admin', 'moderator']);
    }

    /**
     * @return array<string, bool|int|null>
     */
    public function toArray(User $user, ?PlayerProfile $activeProfile = null): array
    {
        if ($activeProfile?->kind === 'child') {
            return [
                'can_access_admin_panel' => false,
                'can_access_member_surface' => true,
                'can_create_tournament' => false,
                'can_request_organizer' => false,
                'has_pending_organizer_request' => false,
                'pending_organizer_request_id' => null,
                'can_request_parent' => false,
                'has_pending_parent_request' => false,
                'pending_parent_request_id' => null,
                'can_review_parent_requests' => false,
                'is_parent' => false,
                'can_view_children' => false,
            ];
        }

        $pendingRequest = TournamentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('status', 'for_verification')
            ->first(['id']);

        $hasPendingOrganizerRequest = $pendingRequest !== null;
        $isOrganizerRequestRoleEligible = $this->isOrganizerRequestRoleEligible($user);
        $canAccessAdminPanel = $user->hasRole('admin');
        $pendingParentRequest = ParentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('status', 'for_verification')
            ->first(['id']);
        $hasPendingParentRequest = $pendingParentRequest !== null;
        $isParentRequestRoleEligible = $this->isParentRequestRoleEligible($user);

        $isParent = $user->hasRole('parent');
        $canUseChildProfileFeatures = $this->canUseChildProfileFeatures();

        return [
            'can_access_admin_panel' => $canAccessAdminPanel,
            'can_access_member_surface' => ! $canAccessAdminPanel,
            'can_create_tournament' => $this->canCreateTournament($user, $activeProfile),
            'can_request_organizer' => $this->canRequestOrganizer($user, $activeProfile),
            'has_pending_organizer_request' => $hasPendingOrganizerRequest,
            'pending_organizer_request_id' => $pendingRequest?->id,
            'can_request_parent' => $this->canRequestParent($user, $activeProfile),
            'has_pending_parent_request' => $hasPendingParentRequest,
            'pending_parent_request_id' => $pendingParentRequest?->id,
            'can_review_parent_requests' => $this->canReviewParentRequests($user, $activeProfile),
            'is_parent' => $isParent,
            'can_view_children' => $canUseChildProfileFeatures && $isParent,
        ];
    }

    private function isMissingChildProfilesTableException(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'child_profiles')
            && (
                str_contains($message, '42S02')
                || str_contains($message, 'Base table or view not found')
                || str_contains($message, 'no such table')
            );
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
