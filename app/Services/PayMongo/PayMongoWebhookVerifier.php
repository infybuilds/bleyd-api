<?php

namespace App\Services\PayMongo;

class PayMongoWebhookVerifier
{
    public function verify(string $rawBody, ?string $signatureHeader): bool
    {
        $secret = (string) config('services.paymongo.webhook_secret');

        if ($secret === '') {
            return false;
        }

        $signatureHeader = trim((string) $signatureHeader);

        if ($signatureHeader === '') {
            return false;
        }

        $timestamp = $this->extractTimestamp($signatureHeader);
        $expectedSignatures = $this->expectedSignatures($rawBody, $secret, $timestamp);
        $providedSignatures = $this->providedSignatures($signatureHeader);

        foreach ($providedSignatures as $providedSignature) {
            foreach ($expectedSignatures as $expectedSignature) {
                if (hash_equals($expectedSignature, $providedSignature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function expectedSignatures(string $rawBody, string $secret, ?string $timestamp): array
    {
        $candidates = [
            hash_hmac('sha256', $rawBody, $secret),
        ];

        if ($timestamp !== null && $timestamp !== '') {
            $candidates[] = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        }

        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $payloadTimestamp = data_get($decoded, 'data.attributes.created_at')
                ?? data_get($decoded, 'data.attributes.timestamp')
                ?? data_get($decoded, 'data.attributes.created');

            if (is_string($payloadTimestamp) && $payloadTimestamp !== '') {
                $candidates[] = hash_hmac('sha256', $payloadTimestamp.'.'.$rawBody, $secret);
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * @return array<int, string>
     */
    private function providedSignatures(string $signatureHeader): array
    {
        $parts = preg_split('/[,\s;]+/', $signatureHeader, -1, PREG_SPLIT_NO_EMPTY);
        $signatures = [];

        foreach ($parts ?: [] as $part) {
            if (str_contains($part, '=')) {
                [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
                $normalizedKey = strtolower(trim($key));

                if (in_array($normalizedKey, ['t', 'ts', 'timestamp'], true)) {
                    continue;
                }

                $value = trim($value);
                if ($value !== '') {
                    $signatures[] = $value;
                }

                continue;
            }

            $value = trim($part);
            if ($value !== '') {
                $signatures[] = $value;
            }
        }

        return array_values(array_unique($signatures));
    }

    private function extractTimestamp(string $signatureHeader): ?string
    {
        $parts = preg_split('/[,\s;]+/', $signatureHeader, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($parts ?: [] as $part) {
            if (! str_contains($part, '=')) {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            if (in_array(strtolower(trim($key)), ['t', 'ts', 'timestamp'], true)) {
                $value = trim($value);

                return $value !== '' ? $value : null;
            }
        }

        return null;
    }
}
