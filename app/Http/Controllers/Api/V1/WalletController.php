<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexWalletTopUpsRequest;
use App\Http\Requests\Api\V1\IndexWalletTransactionsRequest;
use App\Http\Requests\Api\V1\IndexWalletWithdrawalsRequest;
use App\Http\Requests\Api\V1\StoreWalletTopUpRequest;
use App\Http\Requests\Api\V1\StoreWalletWithdrawalRequest;
use App\Http\Resources\Api\V1\WalletResource;
use App\Http\Resources\Api\V1\WalletTopUpResource;
use App\Http\Resources\Api\V1\WalletTransactionResource;
use App\Http\Resources\Api\V1\WalletWithdrawalRequestResource;
use App\Models\WalletTopUp;
use App\Models\WalletWithdrawalRequest;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class WalletController extends Controller
{
    public function __construct(
        private readonly WalletService $walletService
    ) {}

    public function show(IndexWalletTransactionsRequest $request): WalletResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $wallet = $this->walletService->walletFor($actor);
        $wallet->available_bz_minor = $this->walletService->availableBalanceMinorFor($actor);
        $wallet->reserved_bz_minor = $this->walletService->reservedWithdrawalMinorFor($actor);
        $wallet->minimum_top_up_php_minor = $this->walletService->minimumTopUpPhpMinor();
        $wallet->minimum_withdrawal_bz_minor = $this->walletService->minimumWithdrawalBzMinor();
        // PRD-40: expose the processing-fee rate so the player can preview the net payout.
        $wallet->withdrawal_fee_rate_percent = $this->walletService->withdrawalFeeRatePercent();

        return new WalletResource($wallet);
    }

    public function transactions(IndexWalletTransactionsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return WalletTransactionResource::collection(
            $this->walletService
                ->paginateTransactionsForUser($actor, $request->validated())
                ->appends($request->query())
        );
    }

    public function topUps(IndexWalletTopUpsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $topUps = WalletTopUp::query()
            ->where('user_id', $actor->id)
            ->when(
                $request->validated('status'),
                fn ($query, string $status) => $query->where('status', $status)
            )
            ->orderByDesc('id')
            ->paginate((int) ($request->validated('per_page') ?? 20))
            ->appends($request->query());

        return WalletTopUpResource::collection($topUps);
    }

    public function storeTopUp(StoreWalletTopUpRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $topUp = $this->walletService->createTopUpCheckout($actor, $request->validated());

        return (new WalletTopUpResource($topUp))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function withdrawals(IndexWalletWithdrawalsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return WalletWithdrawalRequestResource::collection(
            $this->walletService
                ->paginateWithdrawalsForUser($actor, $request->validated())
                ->appends($request->query())
        );
    }

    public function storeWithdrawal(StoreWalletWithdrawalRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return (new WalletWithdrawalRequestResource(
            $this->walletService->createWithdrawal($actor, $request->validated())
        ))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function withdrawalReceipt(Request $request, WalletWithdrawalRequest $withdrawal)
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return $this->walletService->receiptResponse($actor, $withdrawal);
    }
}
