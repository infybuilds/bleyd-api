<?php

namespace App\Services\Battle;

use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Auth\PlayerProfileSyncService;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;

class BattleInviteTokenService
{
    private const CODE_LENGTH = 6;

    private const MAX_ISSUE_ATTEMPTS = 20;

    public function __construct(
        private readonly PlayerProfileSyncService $playerProfileSyncService
    ) {}

    public function issueFor(PlayerProfile|User $playerProfile): string
    {
        if ($playerProfile instanceof User) {
            $playerProfile = $this->playerProfileSyncService->ensureAccountProfileFor($playerProfile);
        }

        $cache = $this->store();
        $date = Carbon::now()->toDateString();
        $ttl = max(60, Carbon::now()->diffInSeconds(Carbon::now()->endOfDay(), false));
        $profileKey = $this->profileKey((int) $playerProfile->id, $date);

        $existingCode = $cache->get($profileKey);
        if (is_string($existingCode) && $existingCode !== '') {
            $existingProfileId = $cache->get($this->codeKey($existingCode, $date));
            if ((int) $existingProfileId === (int) $playerProfile->id) {
                return $existingCode;
            }
        }

        for ($attempt = 0; $attempt < self::MAX_ISSUE_ATTEMPTS; $attempt++) {
            $code = $this->generateCode();
            $codeKey = $this->codeKey($code, $date);
            $added = $cache->add($codeKey, (int) $playerProfile->id, $ttl);
            if (! $added) {
                continue;
            }

            $cache->put($profileKey, $code, $ttl);

            return $code;
        }

        throw new \RuntimeException('Unable to issue duel invite code.');
    }

    public function resolve(string $token): ?PlayerProfile
    {
        $code = $this->normalizeCode($token);
        if ($code === null) {
            return null;
        }

        $cache = $this->store();
        $date = Carbon::now()->toDateString();
        $profileId = (int) $cache->get($this->codeKey($code, $date), 0);
        if ($profileId <= 0) {
            return null;
        }

        return PlayerProfile::query()->find($profileId);
    }

    private function normalizeCode(string $raw): ?string
    {
        $trimmed = strtoupper(trim($raw));
        if ($trimmed === '') {
            return null;
        }

        $compact = preg_replace('/[^A-Z0-9]/', '', $trimmed) ?? '';
        if (strlen($compact) !== self::CODE_LENGTH) {
            return null;
        }

        return substr($compact, 0, 3).'-'.substr($compact, 3, 3);
    }

    private function generateCode(): string
    {
        $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $maxIndex = strlen($characters) - 1;
        $raw = '';

        for ($index = 0; $index < self::CODE_LENGTH; $index++) {
            $raw .= $characters[random_int(0, $maxIndex)];
        }

        return substr($raw, 0, 3).'-'.substr($raw, 3, 3);
    }

    private function store(): CacheRepository
    {
        $store = config('duel.invite_cache_store');

        if (is_string($store) && $store !== '') {
            return Cache::store($store);
        }

        return Cache::store((string) config('cache.default', 'database'));
    }

    private function codeKey(string $code, string $date): string
    {
        return "battle:duel-invite:code:{$date}:{$code}";
    }

    private function profileKey(int $playerProfileId, string $date): string
    {
        return "battle:duel-invite:profile:{$date}:{$playerProfileId}";
    }
}
