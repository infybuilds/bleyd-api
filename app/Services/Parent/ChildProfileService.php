<?php

namespace App\Services\Parent;

use App\Models\ChildProfile;
use App\Models\ChildAccountUpgrade;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ChildProfileService
{
    public function __construct(
        private readonly PlayerProfileSyncService $playerProfileSyncService,
        private readonly UserCapabilitiesService $userCapabilitiesService,
    ) {}

    public function isFeatureAvailable(): bool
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

    public function ensureFeatureAvailable(): void
    {
        if (! $this->isFeatureAvailable()) {
            abort(503, 'Child profiles are temporarily unavailable until the latest migration is applied.');
        }

        try {
            ChildProfile::query()->select('id')->limit(1)->get();
        } catch (QueryException $exception) {
            if ($this->isMissingChildProfilesTableException($exception)) {
                abort(503, 'Child profiles are temporarily unavailable until the latest migration is applied.');
            }

            throw $exception;
        }
    }

    /**
     * @return Collection<int, ChildProfile>
     */
    public function listForParent(User $parent): Collection
    {
        $this->ensureFeatureAvailable();

        return ChildProfile::query()
            ->with(['region', 'province', 'city'])
            ->where('parent_user_id', $parent->id)
            ->whereNull('graduated_at')
            ->orderBy('created_at')
            ->get();
    }

    public function createForParent(User $parent, array $attributes): ChildProfile
    {
        $this->ensureFeatureAvailable();
        $this->ensureParentHasCapacity($parent);
        $this->ensureBladerNameIsAvailable((string) $attributes['blader_name']);

        $childProfile = ChildProfile::query()->create([
            'parent_user_id' => $parent->id,
            'blader_name' => trim((string) $attributes['blader_name']),
            'first_name' => trim((string) $attributes['first_name']),
            'last_name' => trim((string) $attributes['last_name']),
            'gender' => (string) $attributes['gender'],
            'birthday' => (string) $attributes['birthday'],
            'region_id' => $attributes['region_id'] ?? null,
            'province_id' => $attributes['province_id'] ?? null,
            'city_id' => $attributes['city_id'] ?? null,
        ])->fresh(['region', 'province', 'city']);

        $this->playerProfileSyncService->syncChildProfile($childProfile);

        return $childProfile;
    }

    public function getForParent(User $parent, ChildProfile $childProfile): ChildProfile
    {
        $this->ensureFeatureAvailable();

        return $this->scopedChildProfile($parent, $childProfile);
    }

    public function updateForParent(User $parent, ChildProfile $childProfile, array $attributes): ChildProfile
    {
        $this->ensureFeatureAvailable();
        $childProfile = $this->scopedChildProfile($parent, $childProfile);

        if (array_key_exists('blader_name', $attributes)) {
            throw ValidationException::withMessages([
                'blader_name' => ['Blader names are permanent and cannot be changed.'],
            ]);
        }

        if (array_key_exists('first_name', $attributes)) {
            $attributes['first_name'] = trim((string) $attributes['first_name']);
        }

        if (array_key_exists('last_name', $attributes)) {
            $attributes['last_name'] = trim((string) $attributes['last_name']);
        }

        $childProfile->fill($attributes);
        $childProfile->save();

        $refreshed = $childProfile->fresh(['region', 'province', 'city']);
        $this->playerProfileSyncService->syncChildProfile($refreshed);

        return $refreshed;
    }

    public function deleteForParent(User $parent, ChildProfile $childProfile): void
    {
        $this->ensureFeatureAvailable();

        $scoped = $this->scopedChildProfile($parent, $childProfile);
        if ($scoped->activePendingAccountUpgrade()->exists()) {
            throw ValidationException::withMessages([
                'child' => ['A pending account upgrade must be completed or expire before this child profile can be removed.'],
            ]);
        }

        $this->playerProfileSyncService->deleteChildProfile($scoped);
        $scoped->delete();
    }

    /**
     * @return array{count:int,limit:int,remaining:int}
     */
    public function buildMeta(User $parent, int $count): array
    {
        $limit = $this->userCapabilitiesService->childProfileSlotLimitFor($parent);

        return [
            'count' => $count,
            'limit' => $limit,
            'remaining' => max(0, $limit - $count),
        ];
    }

    private function ensureParentHasCapacity(User $parent): void
    {
        $currentCount = ChildProfile::query()
            ->where('parent_user_id', $parent->id)
            ->whereNull('graduated_at')
            ->count();

        $limit = $this->userCapabilitiesService->childProfileSlotLimitFor($parent);

        if ($currentCount < $limit) {
            return;
        }

        throw ValidationException::withMessages([
            'children' => ["You can only manage up to {$limit} child profile".($limit === 1 ? '' : 's').'.'],
        ]);
    }

    private function ensureBladerNameIsAvailable(string $bladerName, ?int $ignoreChildProfileId = null): void
    {
        $candidate = trim($bladerName);

        if ($candidate === '') {
            return;
        }

        $childProfileQuery = ChildProfile::query()
            ->where('blader_name', $candidate);

        if ($ignoreChildProfileId !== null) {
            $childProfileQuery->whereKeyNot($ignoreChildProfileId);
        }

        if ($childProfileQuery->exists() || User::query()->where('blader_name', $candidate)->exists()) {
            throw ValidationException::withMessages([
                'blader_name' => ['This blader name is already taken.'],
            ]);
        }
    }

    private function scopedChildProfile(User $parent, ChildProfile $childProfile): ChildProfile
    {
        if ((int) $childProfile->parent_user_id !== (int) $parent->id || $childProfile->graduated_at !== null) {
            abort(404);
        }

        return $childProfile;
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
}
