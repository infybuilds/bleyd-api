<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\BattleResource;
use App\Http\Resources\Api\V1\TournamentPlayerResource;
use App\Http\Resources\Api\V1\WalletTransactionResource;
use App\Models\Battle;
use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\TournamentPlayer;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Wallet\WalletMoney;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Per-player audit logs for admins (PRD-18): payments, battles, and joined tournaments for
 * any user. Read-only; gated to admins by the route group.
 */
class AdminUserActivityController extends Controller
{
    public function __construct(
        private readonly WalletService $walletService,
    ) {}

    /**
     * PRD-35: the player's wallet balance for admin support. Post-PRD-38 a pending withdrawal is
     * already debited (held), so the balance is spendable as-is; `reserved_bz` is the on-hold
     * total shown for context, not an amount still sitting inside the balance.
     */
    public function wallet(Request $request, User $user): JsonResponse
    {
        return response()->json([
            'data' => [
                'balance_bz' => WalletMoney::minorToDecimal($this->walletService->walletFor($user)->balance_bz_minor),
                'available_bz' => WalletMoney::minorToDecimal($this->walletService->availableBalanceMinorFor($user)),
                'reserved_bz' => WalletMoney::minorToDecimal($this->walletService->reservedWithdrawalMinorFor($user)),
            ],
        ]);
    }

    public function payments(Request $request, User $user): AnonymousResourceCollection
    {
        $transactions = WalletTransaction::query()
            ->where('user_id', $user->id)
            ->with($this->walletService->transactionContextEagerLoads())
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return WalletTransactionResource::collection($transactions);
    }

    public function battles(Request $request, User $user): AnonymousResourceCollection
    {
        $battles = Battle::query()
            ->with(['playerProfile', 'challengerProfile', 'winnerProfile', 'loserProfile'])
            ->where(function ($builder) use ($user): void {
                $builder
                    ->where('user_id', $user->id)
                    ->orWhere('challenger_id', $user->id);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return BattleResource::collection($battles);
    }

    public function tournaments(Request $request, User $user): AnonymousResourceCollection
    {
        $players = TournamentPlayer::query()
            ->where('user_id', $user->id)
            ->with(['playerProfile', 'category', 'checkedInByUser', 'tournament'])
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return TournamentPlayerResource::collection($players);
    }

    /**
     * PRD-33: a child account's detail header — identity + funding parent. Children have no wallet
     * of their own (PRD-10); balance lives on the parent.
     */
    public function child(ChildProfile $childProfile): JsonResponse
    {
        $childProfile->loadMissing('parent');

        return response()->json([
            'data' => [
                'id' => (int) $childProfile->id,
                'blader_name' => $childProfile->blader_name,
                'account_type' => 'child',
                'parent' => $childProfile->parent
                    ? ['id' => (int) $childProfile->parent->id, 'blader_name' => $childProfile->parent->blader_name]
                    : null,
                'created_at' => $childProfile->created_at,
            ],
        ]);
    }

    /**
     * PRD-33: a child's own payments are the parent-wallet rows attributed to the child profile
     * (PRD-29 `player_profile_id`) — the money came from the parent, but the child initiated it.
     */
    public function childPayments(Request $request, ChildProfile $childProfile): AnonymousResourceCollection
    {
        $profileId = $this->childPlayerProfileId($childProfile);

        $transactions = WalletTransaction::query()
            ->where('player_profile_id', $profileId)
            ->with($this->walletService->transactionContextEagerLoads())
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return WalletTransactionResource::collection($transactions);
    }

    public function childBattles(Request $request, ChildProfile $childProfile): AnonymousResourceCollection
    {
        $profileId = $this->childPlayerProfileId($childProfile);

        $battles = Battle::query()
            ->with(['playerProfile', 'challengerProfile', 'winnerProfile', 'loserProfile'])
            ->where(function ($builder) use ($profileId): void {
                $builder
                    ->where('player_profile_id', $profileId)
                    ->orWhere('challenger_profile_id', $profileId);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return BattleResource::collection($battles);
    }

    public function childTournaments(Request $request, ChildProfile $childProfile): AnonymousResourceCollection
    {
        $profileId = $this->childPlayerProfileId($childProfile);

        $players = TournamentPlayer::query()
            ->where('player_profile_id', $profileId)
            ->with(['playerProfile', 'category', 'checkedInByUser', 'tournament'])
            ->orderByDesc('id')
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return TournamentPlayerResource::collection($players);
    }

    /**
     * Resolve the PlayerProfile that carries a child's activity. Returns 0 when none exists yet so
     * every listing simply comes back empty rather than erroring.
     */
    private function childPlayerProfileId(ChildProfile $childProfile): int
    {
        return (int) (PlayerProfile::query()
            ->where('child_profile_id', $childProfile->id)
            ->value('id') ?? 0);
    }

    private function perPage(Request $request): int
    {
        return max(1, min((int) $request->integer('per_page', 20), 100));
    }
}
