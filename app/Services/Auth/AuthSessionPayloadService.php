<?php

namespace App\Services\Auth;

use App\Http\Resources\Api\V1\PlayerProfileResource;
use App\Models\PlayerProfile;
use App\Models\RankingScore;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

class AuthSessionPayloadService
{
    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver,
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
    public function profilePayload(User $user, PlayerProfile $activeProfile): array
    {
        return $this->authenticatedPayload($user, $activeProfile);
    }

    /**
     * @return array<string, mixed>
     */
    public function sessionPayload(User $user, PlayerProfile $activeProfile): array
    {
        return [
            'authenticated' => true,
            ...$this->authenticatedPayload($user, $activeProfile),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function authenticatedPayload(User $user, PlayerProfile $activeProfile): array
    {
        $profiles = $this->activePlayerProfileResolver->listForUser($user);

        return [
            'account' => $this->serializeAccount($user),
            'active_profile' => (new PlayerProfileResource($activeProfile))->resolve(),
            'profiles' => PlayerProfileResource::collection($profiles)->resolve(),
            'user' => $this->serializeUser($user, $activeProfile),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAccount(User $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'blader_name' => $user->blader_name,
            'roles' => $user->getRoleNames()->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user, PlayerProfile $activeProfile): array
    {
        $capabilities = $this->userCapabilitiesService->toArray($user, $activeProfile);
        $activeRoles = $activeProfile->kind === 'child'
            ? ['player']
            : $user->getRoleNames()->values()->all();

        return [
            'id' => $activeProfile->id,
            'account_user_id' => $user->id,
            'active_profile_id' => $activeProfile->id,
            'active_profile_kind' => $activeProfile->kind,
            'first_name' => $activeProfile->first_name,
            'last_name' => $activeProfile->last_name,
            'gender' => $activeProfile->gender,
            'birthday' => $activeProfile->birthday?->toDateString(),
            'blader_name' => $activeProfile->blader_name,
            'profile_image_path' => $activeProfile->profile_image_path,
            'profile_image_url' => $this->profileImageUrl($activeProfile->profile_image_path),
            'email' => $activeProfile->kind === 'child' ? null : $user->email,
            'email_verified_at' => $activeProfile->kind === 'child' ? null : $user->email_verified_at,
            'roles' => $activeRoles,
            'capabilities' => $capabilities,
            'ranking_points' => (float) (RankingScore::query()
                ->where('player_profile_id', $activeProfile->id)
                ->whereHas('leaderboard', fn ($query) => $query->where('is_active', true)->where('scope_level', 'global'))
                ->sum('points') ?? 0),
            'address' => [
                'region_id' => $activeProfile->region_id,
                'province_id' => $activeProfile->province_id,
                'city_id' => $activeProfile->city_id,
                'region' => $activeProfile->region?->name,
                'province' => $activeProfile->province?->name,
                'city' => $activeProfile->city?->name,
            ],
            'children_count' => $activeProfile->kind === 'child'
                ? null
                : $this->userCapabilitiesService->countManagedChildrenFor($user),
        ];
    }

    private function profileImageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
