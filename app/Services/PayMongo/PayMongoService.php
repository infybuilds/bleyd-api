<?php

namespace App\Services\PayMongo;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class PayMongoService
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function createCheckoutSession(array $attributes, string $idempotencyKey): array
    {
        $secretKey = (string) config('services.paymongo.secret_key');

        if ($secretKey === '') {
            throw ValidationException::withMessages([
                'paymongo' => ['PayMongo secret key is not configured.'],
            ]);
        }

        try {
            $response = Http::baseUrl((string) config('services.paymongo.base_url'))
                ->acceptJson()
                ->asJson()
                ->withBasicAuth($secretKey, '')
                ->withHeader('Idempotency-Key', $idempotencyKey)
                ->connectTimeout(5)
                ->timeout(20)
                ->post('/checkout_sessions', [
                    'data' => [
                        'attributes' => $attributes,
                    ],
                ]);

            $response->throw();
        } catch (RequestException $exception) {
            $errorMessage = $this->extractErrorMessage($exception->response?->json(), $exception->response?->body());

            throw ValidationException::withMessages([
                'paymongo' => ['Unable to create PayMongo checkout session: '.$errorMessage],
            ]);
        }

        return $response->json();
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function extractErrorMessage(?array $payload, ?string $fallback): string
    {
        $detail = data_get($payload, 'errors.0.detail')
            ?? data_get($payload, 'errors.0.title')
            ?? data_get($payload, 'error.message')
            ?? data_get($payload, 'message');

        if (is_string($detail) && trim($detail) !== '') {
            return trim($detail);
        }

        if (is_string($fallback) && trim($fallback) !== '') {
            return trim($fallback);
        }

        return 'PayMongo rejected the request.';
    }
}
