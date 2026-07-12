<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AdjustWalletBalanceRequest;
use App\Http\Requests\Api\V1\ApproveWalletWithdrawalRequest;
use App\Http\Requests\Api\V1\IndexAdminWalletTransactionsRequest;
use App\Http\Requests\Api\V1\IndexWalletTopUpsRequest;
use App\Http\Requests\Api\V1\IndexWalletWithdrawalsRequest;
use App\Http\Requests\Api\V1\RejectWalletWithdrawalRequest;
use App\Http\Requests\Api\V1\UpdateWalletSettingsRequest;
use App\Http\Resources\Api\V1\WalletTopUpResource;
use App\Http\Resources\Api\V1\WalletTransactionResource;
use App\Http\Resources\Api\V1\WalletWithdrawalRequestResource;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletWithdrawalRequest;
use App\Services\Wallet\WalletMoney;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AdminWalletController extends Controller
{
    public function __construct(
        private readonly WalletService $walletService
    ) {}

    public function overview(IndexWalletWithdrawalsRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return response()->json([
            'data' => $this->walletService->overviewForAdmin($actor),
        ]);
    }

    public function transactions(IndexAdminWalletTransactionsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $transactions = $this->walletService
            ->paginateTransactionsForAdmin($actor, $request->validated())
            ->appends($request->query());

        return WalletTransactionResource::collection($transactions);
    }

    public function topUps(IndexWalletTopUpsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(! $actor->hasRole('admin'), Response::HTTP_FORBIDDEN);

        $filters = $request->validated();
        $topUps = WalletTopUp::query()
            ->with('user')
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['user_id']), fn ($query) => $query->where('user_id', (int) $filters['user_id']))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20))
            ->appends($request->query());

        return WalletTopUpResource::collection($topUps);
    }

    public function withdrawals(IndexWalletWithdrawalsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return WalletWithdrawalRequestResource::collection(
            $this->walletService
                ->paginateWithdrawalsForAdmin($actor, $request->validated())
                ->appends($request->query())
        );
    }

    public function approveWithdrawal(
        ApproveWalletWithdrawalRequest $request,
        WalletWithdrawalRequest $withdrawal
    ): WalletWithdrawalRequestResource {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return new WalletWithdrawalRequestResource(
            $this->walletService->approveWithdrawal(
                $actor,
                $withdrawal,
                $request->validated(),
                $request->file('payout_receipt')
            )
        );
    }

    public function rejectWithdrawal(
        RejectWalletWithdrawalRequest $request,
        WalletWithdrawalRequest $withdrawal
    ): WalletWithdrawalRequestResource {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return new WalletWithdrawalRequestResource(
            $this->walletService->rejectWithdrawal(
                $actor,
                $withdrawal,
                $request->validated()
            )
        );
    }

    public function adjustBalance(AdjustWalletBalanceRequest $request, User $user): WalletTransactionResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $validated = $request->validated();

        return new WalletTransactionResource(
            $this->walletService->adjustBalance(
                $actor,
                $user,
                WalletMoney::decimalToMinor($validated['amount_bz']),
                $validated['direction'],
                $validated['reason']
            )
        );
    }

    public function settings(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(! $actor->hasRole('admin'), Response::HTTP_FORBIDDEN);

        return response()->json([
            'data' => [
                'withdrawal_fee_rate_percent' => number_format(
                    $this->walletService->withdrawalFeeRatePercent(),
                    4,
                    '.',
                    ''
                ),
                'minimum_top_up_php' => $this->walletService->minimumTopUpPhp(),
                'tournament_creation_fee_bz' => $this->walletService->tournamentCreationFeeBz(),
                'minimum_withdrawal_bz' => $this->walletService->minimumWithdrawalBz(),
            ],
        ]);
    }

    public function updateSettings(UpdateWalletSettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(! $actor->hasRole('admin'), Response::HTTP_FORBIDDEN);

        $validated = $request->validated();
        $withdrawalFeeRatePercent = number_format(
            max(0.0, (float) $validated['withdrawal_fee_rate_percent']),
            4,
            '.',
            ''
        );
        $minimumTopUpPhp = number_format(
            max(0.01, (float) $validated['minimum_top_up_php']),
            2,
            '.',
            ''
        );

        $this->walletService->updateWithdrawalFeeRatePercent(
            (float) $validated['withdrawal_fee_rate_percent']
        );
        $this->walletService->updateMinimumTopUpPhp(
            (float) $validated['minimum_top_up_php']
        );

        if (array_key_exists('tournament_creation_fee_bz', $validated)) {
            $this->walletService->updateTournamentCreationFeeBz(
                (float) $validated['tournament_creation_fee_bz']
            );
        }
        if (array_key_exists('minimum_withdrawal_bz', $validated)) {
            $this->walletService->updateMinimumWithdrawalBz(
                (float) $validated['minimum_withdrawal_bz']
            );
        }

        return response()->json([
            'data' => [
                'withdrawal_fee_rate_percent' => $withdrawalFeeRatePercent,
                'minimum_top_up_php' => $minimumTopUpPhp,
                'tournament_creation_fee_bz' => $this->walletService->tournamentCreationFeeBz(),
                'minimum_withdrawal_bz' => $this->walletService->minimumWithdrawalBz(),
            ],
        ]);
    }
}
