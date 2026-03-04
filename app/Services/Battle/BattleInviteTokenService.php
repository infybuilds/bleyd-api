<?php

namespace App\Services\Battle;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;

class BattleInviteTokenService
{
    private const CODE_LENGTH = 6;

    private const MAX_ISSUE_ATTEMPTS = 20;

    public function issueFor(User $user): string
    {
        $date = Carbon::now()->toDateString();
        $ttl = max(60, Carbon::now()->diffInSeconds(Carbon::now()->endOfDay(), false));
        $userKey = $this->userKey((int) $user->id, $date);

        $existingCode = Cache::get($userKey);
        if (is_string($existingCode) && $existingCode !== '') {
            $existingUserId = Cache::get($this->codeKey($existingCode, $date));
            if ((int) $existingUserId === (int) $user->id) {
                return $existingCode;
            }
        }

        for ($attempt = 0; $attempt < self::MAX_ISSUE_ATTEMPTS; $attempt++) {
            $code = $this->generateCode();
            $codeKey = $this->codeKey($code, $date);
            $added = Cache::add($codeKey, (int) $user->id, $ttl);
            if (! $added) {
                continue;
            }

            Cache::put($userKey, $code, $ttl);

            return $code;
        }

        throw new \RuntimeException('Unable to issue duel invite code.');
    }

    public function resolve(string $token): ?User
    {
        $code = $this->normalizeCode($token);
        if ($code === null) {
            return null;
        }

        $date = Carbon::now()->toDateString();
        $userId = (int) Cache::get($this->codeKey($code, $date), 0);
        if ($userId <= 0) {
            return null;
        }

        return User::query()->find($userId);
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

    private function codeKey(string $code, string $date): string
    {
        return "battle:duel-invite:code:{$date}:{$code}";
    }

    private function userKey(int $userId, string $date): string
    {
        return "battle:duel-invite:user:{$date}:{$userId}";
    }
}
