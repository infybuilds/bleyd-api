<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PayMongo\PayMongoWebhookVerifier;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PayMongoWebhookController extends Controller
{
    public function __construct(
        private readonly PayMongoWebhookVerifier $webhookVerifier,
        private readonly WalletService $walletService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $signature = $request->header('Paymongo-Signature') ?? $request->header('X-Paymongo-Signature');
        $isVerified = $this->webhookVerifier->verify($rawBody, $signature);

        logger()->debug('PayMongo webhook received', [
            'has_signature' => trim((string) $signature) !== '',
            'signature_prefix' => substr(trim((string) $signature), 0, 24),
            'body_length' => strlen($rawBody),
            'verified' => $isVerified,
        ]);

        abort_if(! $isVerified, Response::HTTP_UNAUTHORIZED, 'Invalid PayMongo webhook signature.');

        $payload = $request->all();
        $this->walletService->processPayMongoWebhookEvent(
            $rawBody,
            is_array($payload) ? $payload : []
        );

        logger()->info('PayMongo webhook processed', [
            'event_type' => (string) data_get($payload, 'data.attributes.type', data_get($payload, 'data.type', data_get($payload, 'type', ''))),
            'resource_type' => (string) data_get($payload, 'type', data_get($payload, 'data.type', '')),
        ]);

        return response()->json([
            'data' => [
                'received' => true,
            ],
        ]);
    }
}
