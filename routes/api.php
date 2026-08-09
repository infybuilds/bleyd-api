<?php

use App\Http\Controllers\Api\V1\AdminAnnouncementController;
use App\Http\Controllers\Api\V1\AdminChildController;
use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Http\Controllers\Api\V1\AdminNewsController;
use App\Http\Controllers\Api\V1\AdminOrganizerGrantController;
use App\Http\Controllers\Api\V1\AdminParentController;
use App\Http\Controllers\Api\V1\AdminRankingScoreController;
use App\Http\Controllers\Api\V1\AdminSponsorController;
use App\Http\Controllers\Api\V1\AdminUserActivityController;
use App\Http\Controllers\Api\V1\AdminUserController;
use App\Http\Controllers\Api\V1\AdminWalletController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AuthSummaryController;
use App\Http\Controllers\Api\V1\BattleController;
use App\Http\Controllers\Api\V1\ChildAccountUpgradeController;
use App\Http\Controllers\Api\V1\ChildProfileController;
use App\Http\Controllers\Api\V1\IncidentReportController;
use App\Http\Controllers\Api\V1\IncidentReportMessageController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\ParentRequestController;
use App\Http\Controllers\Api\V1\PayMongoWebhookController;
use App\Http\Controllers\Api\V1\PublicBladerProfileController;
use App\Http\Controllers\Api\V1\PublicHomeController;
use App\Http\Controllers\Api\V1\RankingController;
use App\Http\Controllers\Api\V1\RequestImageController;
use App\Http\Controllers\Api\V1\TournamentActivityLogController;
use App\Http\Controllers\Api\V1\TournamentBracketGenerationController;
use App\Http\Controllers\Api\V1\TournamentController;
use App\Http\Controllers\Api\V1\TournamentMatchController;
use App\Http\Controllers\Api\V1\TournamentPlayerController;
use App\Http\Controllers\Api\V1\TournamentRegistrationController;
use App\Http\Controllers\Api\V1\TournamentRequestController;
use App\Http\Controllers\Api\V1\TournamentRoundController;
use App\Http\Controllers\Api\V1\TournamentStandingsController;
use App\Http\Controllers\Api\V1\TournamentStationController;
use App\Http\Controllers\Api\V1\WalletController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register'])
        ->middleware('throttle:auth-register');
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:auth-login');
    Route::post('/auth/resend-verification', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:auth-resend-verification');
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:auth-resend-verification');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:auth-login');
    Route::get('/auth/session', [AuthController::class, 'session']);
    Route::get('/auth/summary', [AuthSummaryController::class, 'show']);
    Route::get('/auth/child-account-upgrades/{token}', [ChildAccountUpgradeController::class, 'show']);
    Route::post('/auth/child-account-upgrades/{token}/complete', [ChildAccountUpgradeController::class, 'complete'])
        ->middleware('throttle:auth-login');
    Route::get('/auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::get('/bladers/{playerProfile}', [PublicBladerProfileController::class, 'show']);
    Route::get('/public-home', [PublicHomeController::class, 'show']);

    Route::get('/rankings/types', [RankingController::class, 'types']);
    Route::get('/rankings/boards', [RankingController::class, 'boards']);
    Route::get('/rankings/boards/{board}', [RankingController::class, 'showBoard']);
    Route::get('/rankings/boards/{board}/scores', [RankingController::class, 'scores']);
    Route::get('/rankings/boards/{board}/history', [RankingController::class, 'history']);

    Route::get('/locations/regions', [LocationController::class, 'regions']);
    Route::get('/locations/regions/{region}/provinces', [LocationController::class, 'provinces']);
    Route::get('/locations/provinces/{province}/cities', [LocationController::class, 'cities']);

    Route::get('/tournaments', [TournamentController::class, 'index']);
    Route::get('/tournaments/{tournament}', [TournamentController::class, 'show']);
    Route::middleware('tournament_visible')->group(function (): void {
        Route::get('/tournaments/{tournament}/rounds', [TournamentRoundController::class, 'index']);
        Route::get('/tournaments/{tournament}/activity-logs', [TournamentActivityLogController::class, 'index']);
        Route::get('/tournaments/{tournament}/rounds/{round}', [TournamentRoundController::class, 'show']);
        Route::get('/tournaments/{tournament}/registrations', [TournamentRegistrationController::class, 'show']);
        Route::get('/tournaments/{tournament}/stations', [TournamentStationController::class, 'index']);
        Route::get('/tournaments/{tournament}/stations/{station}', [TournamentStationController::class, 'show']);
        Route::get('/tournaments/{tournament}/matches', [TournamentMatchController::class, 'index']);
        Route::get('/tournaments/{tournament}/matches/{match}', [TournamentMatchController::class, 'show']);
        Route::get('/tournaments/{tournament}/players', [TournamentPlayerController::class, 'index']);
        Route::get('/tournaments/{tournament}/players/{player}', [TournamentPlayerController::class, 'show']);
        Route::get('/tournaments/{tournament}/standings', [TournamentStandingsController::class, 'show']);
    });
    Route::post('/webhooks/paymongo', [PayMongoWebhookController::class, 'handle']);

    Route::middleware(['auth:sanctum', 'verified', 'not_suspended'])->group(function (): void {
        Route::get('/incidents/reports', [IncidentReportController::class, 'index']);
        Route::get('/incidents/reports/{report}', [IncidentReportController::class, 'show']);
        Route::get('/incidents/reports/{report}/comments', [IncidentReportController::class, 'comments']);
        Route::post('/incidents/reports/{report}/appeal', [IncidentReportController::class, 'appeal']);
        Route::post('/incidents/reports/{report}/admit', [IncidentReportController::class, 'admit']);
        Route::patch('/incidents/reports/{report}/decision', [IncidentReportController::class, 'decision']);
        Route::get('/incidents/reports/{report}/messages', [IncidentReportMessageController::class, 'index']);
        Route::post('/incidents/reports/{report}/messages', [IncidentReportMessageController::class, 'store']);

        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead']);

        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/profile', [AuthController::class, 'profile']);
        Route::patch('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::post('/auth/profile', [AuthController::class, 'updateProfile']);

        Route::post('/organizer-requests', [TournamentRequestController::class, 'store']);
        Route::delete('/organizer-requests/{tournamentRequest}', [TournamentRequestController::class, 'cancel']);
        Route::post('/parent-requests', [ParentRequestController::class, 'store']);
        Route::delete('/parent-requests/{parentRequest}', [ParentRequestController::class, 'cancel']);

        Route::get('/wallet', [WalletController::class, 'show']);
        Route::get('/wallet/transactions', [WalletController::class, 'transactions']);
        Route::get('/wallet/top-ups', [WalletController::class, 'topUps']);
        Route::post('/wallet/top-ups', [WalletController::class, 'storeTopUp']);
        Route::get('/wallet/withdrawals', [WalletController::class, 'withdrawals']);
        Route::get('/wallet/withdrawals/{withdrawal}/receipt', [WalletController::class, 'withdrawalReceipt'])
            ->name('wallet.withdrawals.receipt');
        Route::post('/wallet/withdrawals', [WalletController::class, 'storeWithdrawal']);

        Route::middleware(['role:admin|moderator,sanctum'])->group(function (): void {
            Route::get('/request-images/{type}/{requestId}/{field}', [RequestImageController::class, 'show'])
                ->whereIn('type', ['parent', 'organizer'])
                ->whereIn('field', ['id_front_image', 'id_back_image'])
                ->name('request-images.show');
        });

        Route::middleware(['role:admin,sanctum'])->group(function (): void {
            Route::get('/admin/overview', [AdminDashboardController::class, 'overview']);
            Route::get('/admin/parents', [AdminParentController::class, 'index']);
            Route::get('/admin/parents/{parent}', [AdminParentController::class, 'show']);
            Route::delete('/admin/parents/{parent}', [AdminParentController::class, 'destroy']);
            Route::delete('/admin/children/{childProfile}', [AdminChildController::class, 'destroy']);
            Route::post('/admin/children/{childProfile}/migrate', [AdminChildController::class, 'migrate']);
            Route::get('/admin/organizer-grants', [AdminDashboardController::class, 'organizerGrants']);
            Route::post('/admin/organizer-grants/{organizerGrant}/revoke', [AdminOrganizerGrantController::class, 'revoke']);
            Route::post('/admin/organizer-grants/{organizerGrant}/reactivate', [AdminOrganizerGrantController::class, 'reactivate']);
            Route::patch('/admin/organizer-grants/{organizerGrant}', [AdminOrganizerGrantController::class, 'update']);
            Route::get('/admin/rankings/boards/{board}/scores', [AdminRankingScoreController::class, 'index']);
            Route::patch('/admin/rankings/scores/{score}', [AdminRankingScoreController::class, 'update']);
            Route::delete('/admin/rankings/scores/{score}', [AdminRankingScoreController::class, 'destroy']);
            Route::get('/admin/users', [AdminUserController::class, 'index']);
            Route::post('/admin/users/{user}/suspend', [AdminUserController::class, 'suspend']);
            Route::post('/admin/users/{user}/unsuspend', [AdminUserController::class, 'unsuspend']);
            Route::get('/admin/users/{user}/wallet', [AdminUserActivityController::class, 'wallet']);
            Route::get('/admin/users/{user}/payments', [AdminUserActivityController::class, 'payments']);
            Route::get('/admin/users/{user}/battles', [AdminUserActivityController::class, 'battles']);
            Route::get('/admin/users/{user}/tournaments', [AdminUserActivityController::class, 'tournaments']);
            // PRD-33: child accounts get their own directory detail + independent activity views.
            Route::get('/admin/children/{childProfile}', [AdminUserActivityController::class, 'child']);
            Route::get('/admin/children/{childProfile}/payments', [AdminUserActivityController::class, 'childPayments']);
            Route::get('/admin/children/{childProfile}/battles', [AdminUserActivityController::class, 'childBattles']);
            Route::get('/admin/children/{childProfile}/tournaments', [AdminUserActivityController::class, 'childTournaments']);
            Route::get('/admin/audit-logs', [AuditLogController::class, 'index']);
            Route::get('/admin/wallet/overview', [AdminWalletController::class, 'overview']);
            Route::get('/admin/wallet/transactions', [AdminWalletController::class, 'transactions']);
            Route::get('/admin/wallet/top-ups', [AdminWalletController::class, 'topUps']);
            Route::get('/admin/wallet/withdrawals', [AdminWalletController::class, 'withdrawals']);
            Route::post('/admin/wallet/withdrawals/{withdrawal}/approve', [AdminWalletController::class, 'approveWithdrawal']);
            Route::post('/admin/wallet/withdrawals/{withdrawal}/reject', [AdminWalletController::class, 'rejectWithdrawal']);
            Route::post('/admin/wallet/users/{user}/adjust', [AdminWalletController::class, 'adjustBalance']);
            Route::get('/admin/wallet/settings', [AdminWalletController::class, 'settings']);
            Route::patch('/admin/wallet/settings', [AdminWalletController::class, 'updateSettings']);
            Route::get('/organizer-requests', [TournamentRequestController::class, 'index']);
            Route::patch('/organizer-requests/{tournamentRequest}', [TournamentRequestController::class, 'review']);
        });

        Route::middleware(['role:admin|moderator,sanctum'])->group(function (): void {
            Route::get('/parent-requests', [ParentRequestController::class, 'index']);
            Route::patch('/parent-requests/{parentRequest}', [ParentRequestController::class, 'review']);

            Route::apiResource('admin/news', AdminNewsController::class)
                ->parameters(['news' => 'newsArticle']);
            Route::apiResource('admin/announcements', AdminAnnouncementController::class);
            Route::apiResource('admin/sponsors', AdminSponsorController::class);
        });

        Route::middleware(['role:parent,sanctum'])->group(function (): void {
            Route::get('/parent/children', [ChildProfileController::class, 'index']);
            Route::post('/parent/children', [ChildProfileController::class, 'store']);
            Route::get('/parent/children/{childProfile}', [ChildProfileController::class, 'show']);
            Route::patch('/parent/children/{childProfile}', [ChildProfileController::class, 'update']);
            Route::delete('/parent/children/{childProfile}', [ChildProfileController::class, 'destroy']);
            Route::post('/parent/children/{childProfile}/upgrade-account', [ChildAccountUpgradeController::class, 'store']);
        });

        Route::get('/duels/invite', [BattleController::class, 'invite']);
        Route::post('/duels/challenges', [BattleController::class, 'store']);
        Route::get('/duels/current', [BattleController::class, 'current'])
            ->middleware('throttle:duel-current');
        Route::get('/duels/stream', [BattleController::class, 'stream']);
        Route::get('/duels/history', [BattleController::class, 'history']);
        Route::post('/duels/{battle}/accept', [BattleController::class, 'accept']);
        Route::post('/duels/{battle}/start', [BattleController::class, 'start']);
        Route::post('/duels/{battle}/decline', [BattleController::class, 'decline']);
        Route::post('/duels/{battle}/cancel', [BattleController::class, 'cancel']);
        Route::post('/duels/{battle}/end', [BattleController::class, 'end']);
        Route::post('/duels/{battle}/report', [BattleController::class, 'report']);
        Route::post('/duels/{battle}/result', [BattleController::class, 'result']);

        Route::post('/tournaments', [TournamentController::class, 'store']);
        Route::put('/tournaments/{tournament}', [TournamentController::class, 'update']);
        Route::patch('/tournaments/{tournament}', [TournamentController::class, 'update']);
        Route::delete('/tournaments/{tournament}', [TournamentController::class, 'destroy']);
        Route::match(
            ['put', 'patch'],
            '/tournaments/{tournament}/registrations',
            [TournamentRegistrationController::class, 'upsert']
        );
        Route::post('/tournaments/{tournament}/players', [TournamentPlayerController::class, 'store']);
        Route::post('/tournaments/{tournament}/guest-players', [TournamentPlayerController::class, 'storeGuest']);
        Route::put('/tournaments/{tournament}/players/{player}', [TournamentPlayerController::class, 'update']);
        Route::patch('/tournaments/{tournament}/players/{player}', [TournamentPlayerController::class, 'update']);
        Route::delete('/tournaments/{tournament}/players/{player}', [TournamentPlayerController::class, 'destroy']);
        // PRD-28: self-withdrawal request lifecycle (player requests → organizer approves/declines).
        Route::post('/tournaments/{tournament}/players/{player}/withdrawal-request', [TournamentPlayerController::class, 'requestWithdrawal']);
        Route::delete('/tournaments/{tournament}/players/{player}/withdrawal-request', [TournamentPlayerController::class, 'cancelWithdrawalRequest']);
        Route::post('/tournaments/{tournament}/players/{player}/withdrawal-request/approve', [TournamentPlayerController::class, 'approveWithdrawal']);
        Route::post('/tournaments/{tournament}/players/{player}/withdrawal-request/decline', [TournamentPlayerController::class, 'declineWithdrawal']);
        // PRD-34: organizer refunds a blader's fee while keeping them registered.
        Route::post('/tournaments/{tournament}/players/{player}/refund', [TournamentPlayerController::class, 'refund']);
        Route::post('/tournaments/{tournament}/players/{player}/check-in', [TournamentPlayerController::class, 'checkIn']);
        Route::post('/tournaments/{tournament}/players/{player}/approve', [TournamentPlayerController::class, 'approve']);
        Route::post('/tournaments/{tournament}/players/{player}/decline', [TournamentPlayerController::class, 'decline']);
        Route::post('/tournaments/{tournament}/players/{player}/accept', [TournamentPlayerController::class, 'accept']);
        Route::post('/tournaments/{tournament}/players/reassign-seeds', [TournamentPlayerController::class, 'reassignSeeds']);
        Route::post('/tournaments/{tournament}/stations', [TournamentStationController::class, 'store']);
        Route::put('/tournaments/{tournament}/stations/{station}', [TournamentStationController::class, 'update']);
        Route::patch('/tournaments/{tournament}/stations/{station}', [TournamentStationController::class, 'update']);
        Route::delete('/tournaments/{tournament}/stations/{station}', [TournamentStationController::class, 'destroy']);
        Route::put('/tournaments/{tournament}/matches/{match}', [TournamentMatchController::class, 'update']);
        Route::patch('/tournaments/{tournament}/matches/{match}', [TournamentMatchController::class, 'update']);
        Route::post('/tournaments/{tournament}/matches/{match}/report-result', [TournamentMatchController::class, 'reportResult']);
        Route::post('/tournaments/{tournament}/start', [TournamentBracketGenerationController::class, 'start']);
        Route::post(
            '/tournaments/{tournament}/bracket/swiss/generate-next-round',
            [TournamentBracketGenerationController::class, 'generateSwissNextRound']
        );
        Route::match(
            ['put', 'patch'],
            '/tournaments/{tournament}/bracket/swiss/settings',
            [TournamentBracketGenerationController::class, 'updateSwissRounds']
        );
        Route::post(
            '/tournaments/{tournament}/bracket/double-stage/generate-finals',
            [TournamentBracketGenerationController::class, 'generateDoubleStageFinals']
        );
        Route::post('/tournaments/{tournament}/end', [TournamentBracketGenerationController::class, 'end']);
    });
});

Route::middleware(['auth:sanctum', 'verified'])->get('/user', function (Request $request) {
    return $request->user();
});
