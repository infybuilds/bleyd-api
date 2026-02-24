<?php

namespace App\Services\Battle;

use App\Models\User;
use Illuminate\Support\Carbon;

class BattleInviteTokenService
{
    public function issueFor(User $user): string
    {
        $payload = [
            'uid' => (int) $user->id,
            'date' => Carbon::now()->toDateString(),
        ];

        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $encoded = $this->base64UrlEncode($json);
        $signature = hash_hmac('sha256', $encoded, $this->secret());

        return "{$encoded}.{$signature}";
    }

    public function resolve(string $token): ?User
    {
        $token = trim($token);
        if ($token === '' || ! str_contains($token, '.')) {
            return null;
        }

        [$encoded, $signature] = explode('.', $token, 2);
        if ($encoded === '' || $signature === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $encoded, $this->secret());
        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $decoded = $this->base64UrlDecode($encoded);
        if ($decoded === null) {
            return null;
        }

        try {
            /** @var array{uid?:mixed,date?:mixed} $payload */
            $payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $date = isset($payload['date']) ? (string) $payload['date'] : '';
        $userId = isset($payload['uid']) ? (int) $payload['uid'] : 0;

        if ($userId <= 0 || $date !== Carbon::now()->toDateString()) {
            return null;
        }

        return User::query()->find($userId);
    }

    private function secret(): string
    {
        return (string) config('app.key', 'bleyd-battle-invite-key');
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
