<?php

namespace App\Services\Auth;

use App\Models\PlayerProfile;
use App\Models\RankingScore;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class AuthSummaryPayloadService
{
    public function __construct(
        private readonly UserCapabilitiesService $userCapabilitiesService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function guestPayload(): array
    {
        return [
            'authenticated' => false,
            'account' => null,
            'active_profile' => null,
            'profiles' => [],
            'user' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryPayload(User $user, PlayerProfile $activeProfile): array
    {
        $cacheKey = sprintf(
            'auth_summary:v1:user:%d:profile:%d',
            (int) $user->id,
            (int) $activeProfile->id
        );

        return Cache::remember($cacheKey, now()->addSeconds(15), function () use ($user, $activeProfile): array {
            $activeRoles = $activeProfile->kind === 'child'
                ? ['player']
                : $user->getRoleNames()->values()->all();

            $profile = $this->serializeProfile($activeProfile);

            return [
                'authenticated' => true,
                'account' => [
                    'id' => (int) $user->id,
                    'blader_name' => $user->blader_name,
                    'roles' => $user->getRoleNames()->values()->all(),
                ],
                'active_profile' => $profile,
                'profiles' => [$profile],
                'user' => [
                    'id' => (int) $activeProfile->id,
                    'account_user_id' => (int) $user->id,
                    'active_profile_id' => (int) $activeProfile->id,
                    'active_profile_kind' => $activeProfile->kind,
                    'blader_name' => $activeProfile->blader_name,
                    'roles' => $activeRoles,
                    'capabilities' => $this->serializeCapabilities($user, $activeProfile),
                    'ranking_points' => $this->resolveRankingPoints($activeProfile),
                ],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeProfile(PlayerProfile $profile): array
    {
        return [
            'id' => (int) $profile->id,
            'kind' => $profile->kind,
            'owner_user_id' => $profile->owner_user_id,
            'user_id' => $profile->user_id,
            'child_profile_id' => $profile->child_profile_id,
            'blader_name' => $profile->blader_name,
        ];
    }

    /**
     * @return array<string, bool|int|null>
     */
    private function serializeCapabilities(User $user, PlayerProfile $activeProfile): array
    {
        if ($activeProfile->kind === 'child') {
            return [
                'can_access_admin_panel' => false,
                'can_access_member_surface' => true,
                'can_review_parent_requests' => false,
                'is_parent' => false,
                'can_view_children' => false,
            ];
        }

        $isAdmin = $user->hasRole('admin');
        $isParent = $user->hasRole('parent');

        return [
            'can_access_admin_panel' => $isAdmin,
            'can_access_member_surface' => ! $isAdmin,
            'can_review_parent_requests' => $user->hasAnyRole(['admin', 'moderator']),
            'is_parent' => $isParent,
            'can_view_children' => $isParent && $this->userCapabilitiesService->canUseChildProfileFeatures(),
        ];
    }

    private function resolveRankingPoints(PlayerProfile $activeProfile): float
    {
        return (float) (RankingScore::query()
            ->where('player_profile_id', (int) $activeProfile->id)
            ->whereHas('leaderboard', fn ($query) => $query
                ->where('is_active', true)
                ->where('scope_level', 'global'))
            ->sum('points') ?? 0);
    }
}
