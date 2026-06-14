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

        abort_if(
            ! $this->webhookVerifier->verify($rawBody, $signature),
            Response::HTTP_UNAUTHORIZED,
            'Invalid PayMongo webhook signature.'
        );

        $payload = $request->all();
        $this->walletService->processPayMongoWebhook(is_array($payload) ? $payload : []);

        return response()->json([
            'data' => [
                'received' => true,
            ],
        ]);
    }
}
