<?php

namespace App\Services\Auth;

use App\Models\ChildProfile;
use App\Models\OrganizerGrant;
use App\Models\ParentRequest;
use App\Models\PlayerProfile;
use App\Models\TournamentRequest;
use App\Models\User;
use App\Services\Wallet\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

class UserCapabilitiesService
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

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

    public function freeTournamentCreationsRemainingFor(User $user): int
    {
        $grant = $this->activeOrganizerGrantFor($user);

        return max(0, (int) ($grant?->free_tournament_creations_remaining ?? 0));
    }

    public function isOrganizerRequestRoleEligible(User $user): bool
    {
        if ($user->hasAnyRole(['admin', 'moderator'])) {
            return false;
        }

        // A revoked organizer must be reinstated by an admin (PRD-06 §6) — they cannot
        // self-reapply.
        $grant = $user->organizerGrant()->first();
        if ($grant !== null && $grant->status === OrganizerGrant::STATUS_REVOKED) {
            return false;
        }

        // A never-organizer or an expired/downgraded organizer (grant no longer active)
        // may apply or renew. Only an organizer with a currently-active grant is blocked
        // from re-applying (PRD-06).
        return ! $this->hasActiveOrganizerGrant($user);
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
            ->where('request_type', ParentRequest::TYPE_PARENT_ACCESS)
            ->where('status', ParentRequest::STATUS_FOR_VERIFICATION)
            ->exists();
    }

    public function hasPendingAdditionalChildSlotRequest(User $user): bool
    {
        return ParentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('request_type', ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT)
            ->where('status', ParentRequest::STATUS_FOR_VERIFICATION)
            ->exists();
    }

    public function approvedAdditionalChildSlotsFor(User $user): int
    {
        return (int) ParentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('request_type', ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT)
            ->where('status', ParentRequest::STATUS_APPROVED)
            ->sum('requested_additional_slots');
    }

    public function childProfileSlotLimitFor(User $user): int
    {
        return ChildProfile::MAX_PROFILES_PER_PARENT + $this->approvedAdditionalChildSlotsFor($user);
    }

    public function canRequestAdditionalChildSlot(User $user, ?PlayerProfile $activeProfile = null): bool
    {
        if ($activeProfile?->kind === 'child') {
            return false;
        }

        if (! $user->hasRole('parent') || ! $this->canUseChildProfileFeatures()) {
            return false;
        }

        if ($this->hasPendingAdditionalChildSlotRequest($user)) {
            return false;
        }

        $count = $this->countManagedChildrenFor($user);

        if ($count === null) {
            return false;
        }

        return $count >= $this->childProfileSlotLimitFor($user);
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
     * PRD-36: admins and moderators can supervise (view + manage) any tournament they do not own.
     * Money-moving actions (refund, paid-player removal, withdrawal approve/decline) stay owner-only
     * and are NOT granted by this capability.
     */
    public function canSuperviseTournaments(User $user, ?PlayerProfile $activeProfile = null): bool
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
                'can_request_additional_child_slot' => false,
                'has_pending_additional_child_slot_request' => false,
                'pending_additional_child_slot_request_id' => null,
                'child_profile_slot_limit' => 0,
                'can_review_parent_requests' => false,
                'can_supervise_tournaments' => false,
                'is_parent' => false,
                'can_view_children' => false,
                'free_tournament_creations_remaining' => 0,
                'tournament_creation_fee_bz' => (float) $this->walletService->tournamentCreationFeeBz(),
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
            ->where('request_type', ParentRequest::TYPE_PARENT_ACCESS)
            ->where('status', ParentRequest::STATUS_FOR_VERIFICATION)
            ->first(['id']);
        $hasPendingParentRequest = $pendingParentRequest !== null;
        $isParentRequestRoleEligible = $this->isParentRequestRoleEligible($user);
        $pendingAdditionalChildSlotRequest = ParentRequest::query()
            ->where('requester_user_id', (int) $user->id)
            ->where('request_type', ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT)
            ->where('status', ParentRequest::STATUS_FOR_VERIFICATION)
            ->first(['id']);
        $hasPendingAdditionalChildSlotRequest = $pendingAdditionalChildSlotRequest !== null;

        $isParent = $user->hasRole('parent');
        $canUseChildProfileFeatures = $this->canUseChildProfileFeatures();
        $childProfileSlotLimit = $isParent && $canUseChildProfileFeatures
            ? $this->childProfileSlotLimitFor($user)
            : 0;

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
            'can_request_additional_child_slot' => $this->canRequestAdditionalChildSlot($user, $activeProfile),
            'has_pending_additional_child_slot_request' => $hasPendingAdditionalChildSlotRequest,
            'pending_additional_child_slot_request_id' => $pendingAdditionalChildSlotRequest?->id,
            'child_profile_slot_limit' => $childProfileSlotLimit,
            'can_review_parent_requests' => $this->canReviewParentRequests($user, $activeProfile),
            'can_supervise_tournaments' => $this->canSuperviseTournaments($user, $activeProfile),
            'is_parent' => $isParent,
            'can_view_children' => $canUseChildProfileFeatures && $isParent,
            'free_tournament_creations_remaining' => $this->freeTournamentCreationsRemainingFor($user),
            'tournament_creation_fee_bz' => (float) $this->walletService->tournamentCreationFeeBz(),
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
        $grant = $this->activeOrganizerGrantFor($user);

        return $grant !== null
            && $grant->valid_until !== null
            && $grant->valid_until->gte(now()->startOfDay());
    }

    private function activeOrganizerGrantFor(User $user): ?OrganizerGrant
    {
        $grant = $user->organizerGrant()->first();
        $today = now()->startOfDay();

        if (! $grant) {
            return null;
        }

        if ($grant->status !== 'active') {
            return null;
        }

        if ($grant->valid_until === null || $grant->valid_until->lt($today)) {
            return null;
        }

        return $grant;
    }
}
