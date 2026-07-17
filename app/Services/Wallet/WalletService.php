<?php

namespace App\Services\Wallet;

use App\Models\PayMongoWebhookEvent;
use App\Models\TournamentPlayer;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletSetting;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Models\WalletWithdrawalRequest;
use App\Notifications\WalletWithdrawalProcessedNotification;
use App\Services\Audit\AuditLogger;
use App\Services\PayMongo\PayMongoService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class WalletService
{
    private const DEFAULT_MINIMUM_TOP_UP_PHP = '50.00';

    public function __construct(
        private readonly PayMongoService $payMongoService,
        private readonly AuditLogger $auditLogger
    ) {}

    /**
     * Wallets are strictly User-scoped (PRD-10 invariants):
     *  I1 — a child profile has no Wallet of its own; child-attributable spend resolves to
     *       the parent User's wallet (never a wallet keyed on child_profile_id).
     *  I2 — a graduated child becomes a new User with a fresh, zero-balance wallet; no
     *       balance transfers in either direction.
     *  I3 — no wallet operation keys on child_profile_id; this method only ever keys on User.
     * These are guarded by tests/Feature/Wallet/ChildWalletInvariantTest.php — do not add a
     * child_profile_id column or a per-child balance.
     */
    public function walletFor(User $user): Wallet
    {
        return Wallet::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['balance_bz_minor' => 0]
        );
    }

    public function withdrawalFeeRatePercent(): float
    {
        return max(0.0, (float) ($this->walletSettingValue(WalletSetting::WITHDRAWAL_FEE_RATE_PERCENT) ?? 0));
    }

    public function updateWithdrawalFeeRatePercent(float $rate): WalletSetting
    {
        return $this->updateWalletSetting(
            WalletSetting::WITHDRAWAL_FEE_RATE_PERCENT,
            number_format(max(0.0, $rate), 4, '.', '')
        );
    }

    public function minimumTopUpPhpMinor(): int
    {
        $configuredFallbackMinor = $this->configuredMinimumTopUpPhpMinor();
        $storedMinimumTopUpPhp = $this->walletSettingValue(WalletSetting::MINIMUM_TOP_UP_PHP);

        if ($storedMinimumTopUpPhp === null) {
            return $configuredFallbackMinor;
        }

        $storedMinor = WalletMoney::decimalToMinor($storedMinimumTopUpPhp);

        return $storedMinor > 0 ? $storedMinor : $configuredFallbackMinor;
    }

    public function minimumTopUpPhp(): string
    {
        return WalletMoney::minorToDecimal($this->minimumTopUpPhpMinor());
    }

    public function updateMinimumTopUpPhp(float $amountPhp): WalletSetting
    {
        return $this->updateWalletSetting(
            WalletSetting::MINIMUM_TOP_UP_PHP,
            number_format(max(0.01, $amountPhp), 2, '.', '')
        );
    }

    /**
     * Tournament creation fee (PRD-12) — admin-configurable, stored in BZ, single source of
     * truth for both the charge and the organizer-facing fee display. Falls back to config.
     */
    public function tournamentCreationFeeMinor(): int
    {
        $stored = $this->walletSettingValue(WalletSetting::TOURNAMENT_CREATION_FEE_BZ);
        if ($stored !== null) {
            return max(0, WalletMoney::decimalToMinor($stored));
        }

        return max(0, WalletMoney::decimalToMinor((string) config('wallet.tournament_creation_fee_bz', '25.00')));
    }

    public function tournamentCreationFeeBz(): string
    {
        return WalletMoney::minorToDecimal($this->tournamentCreationFeeMinor());
    }

    public function updateTournamentCreationFeeBz(float $amountBz): WalletSetting
    {
        return $this->updateWalletSetting(
            WalletSetting::TOURNAMENT_CREATION_FEE_BZ,
            number_format(max(0.0, $amountBz), 2, '.', '')
        );
    }

    /**
     * Minimum withdrawal amount (PRD-21) — admin-configurable, stored in BZ. Falls back to config.
     */
    public function minimumWithdrawalBzMinor(): int
    {
        $stored = $this->walletSettingValue(WalletSetting::MINIMUM_WITHDRAWAL_BZ);
        if ($stored !== null) {
            $minor = WalletMoney::decimalToMinor($stored);

            return $minor > 0 ? $minor : $this->configuredMinimumWithdrawalBzMinor();
        }

        return $this->configuredMinimumWithdrawalBzMinor();
    }

    public function minimumWithdrawalBz(): string
    {
        return WalletMoney::minorToDecimal($this->minimumWithdrawalBzMinor());
    }

    public function updateMinimumWithdrawalBz(float $amountBz): WalletSetting
    {
        return $this->updateWalletSetting(
            WalletSetting::MINIMUM_WITHDRAWAL_BZ,
            number_format(max(0.01, $amountBz), 2, '.', '')
        );
    }

    private function configuredMinimumWithdrawalBzMinor(): int
    {
        $configured = WalletMoney::decimalToMinor((string) config('wallet.minimum_withdrawal_bz', '50.00'));

        return $configured > 0 ? $configured : WalletMoney::decimalToMinor('50.00');
    }

    public function reservedWithdrawalMinorFor(User $user): int
    {
        return (int) WalletWithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->where('status', WalletWithdrawalRequest::STATUS_PENDING)
            ->sum('amount_bz_minor');
    }

    public function availableBalanceMinorFor(User $user): int
    {
        // PRD-38: pending withdrawals are now debited (held) at request time, so the real
        // balance already excludes them — do not subtract reserved again (double-count).
        return max(0, $this->walletFor($user)->balance_bz_minor);
    }

    public function chargeTournamentCreationFee(
        User $actor,
        int $amountMinor,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null
    ): void {
        if ($amountMinor <= 0) {
            return;
        }

        $wallet = $this->walletFor($actor);
        $lockedWallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

        if ($lockedWallet->balance_bz_minor < $amountMinor) {
            throw ValidationException::withMessages([
                'wallet' => ['Organizer wallet balance is insufficient for tournament creation.'],
            ]);
        }

        $before = $lockedWallet->balance_bz_minor;
        $after = $before - $amountMinor;

        $lockedWallet->balance_bz_minor = $after;
        $lockedWallet->save();

        WalletTransaction::query()->create([
            'wallet_id' => $lockedWallet->id,
            'user_id' => $actor->id,
            'actor_user_id' => $actor->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_CREATION,
            'amount_bz_minor' => $amountMinor,
            'balance_before_bz_minor' => $before,
            'balance_after_bz_minor' => $after,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'reference' => $this->reference('BLEYDPH'),
            'notes' => $notes ?? 'Tournament creation fee.',
        ]);
    }

    public const ADJUSTMENT_CREDIT = 'credit';

    public const ADJUSTMENT_DEBIT = 'debit';

    /**
     * PRD-30: an admin manually credits or debits a player's wallet (comps, error corrections,
     * promos, support). Reuses the locked-wallet pattern; the balance change, the ledger row, and
     * the audit entry commit or roll back together.
     */
    public function adjustBalance(
        User $admin,
        User $target,
        int $amountMinor,
        string $direction,
        string $reason
    ): WalletTransaction {
        $this->ensureAdmin($admin);

        if (! in_array($direction, [self::ADJUSTMENT_CREDIT, self::ADJUSTMENT_DEBIT], true)) {
            throw ValidationException::withMessages([
                'direction' => ['Adjustment direction must be credit or debit.'],
            ]);
        }

        if ($amountMinor <= 0) {
            throw ValidationException::withMessages([
                'amount_bz' => ['Adjustment amount must be greater than zero.'],
            ]);
        }

        return DB::transaction(function () use ($admin, $target, $amountMinor, $direction, $reason): WalletTransaction {
            $wallet = $this->walletFor($target);
            $lockedWallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $before = $lockedWallet->balance_bz_minor;
            $isCredit = $direction === self::ADJUSTMENT_CREDIT;

            if (! $isCredit && $before < $amountMinor) {
                throw ValidationException::withMessages([
                    'amount_bz' => ['The wallet balance is insufficient for this removal.'],
                ]);
            }

            $after = $isCredit ? $before + $amountMinor : $before - $amountMinor;

            $lockedWallet->balance_bz_minor = $after;
            $lockedWallet->save();

            $reference = $this->reference('ADJ');

            $transaction = WalletTransaction::query()->create([
                'wallet_id' => $lockedWallet->id,
                'user_id' => $target->id,
                'actor_user_id' => $admin->id,
                'type' => $isCredit ? WalletTransaction::TYPE_CREDIT : WalletTransaction::TYPE_DEBIT,
                'category' => WalletTransaction::CATEGORY_MANUAL_ADJUSTMENT,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $before,
                'balance_after_bz_minor' => $after,
                'reference' => $reference,
                'notes' => $reason,
            ]);

            $this->auditLogger->record($admin, 'wallet.adjust', $target, [
                'direction' => $direction,
                'amount_bz_minor' => $amountMinor,
                'reference' => $reference,
                'reason' => $reason,
                'balance_after_bz_minor' => $after,
            ]);

            return $transaction;
        });
    }

    /**
     * Log a free-credit tournament creation (PRD-02) as a zero-amount, balance-neutral row so
     * every creation — including those covered by a free grant — appears in the admin ledger.
     */
    public function recordFreeTournamentCreation(
        User $actor,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null
    ): void {
        $wallet = $this->walletFor($actor);
        $balance = $wallet->balance_bz_minor;

        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $actor->id,
            'actor_user_id' => $actor->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_TOURNAMENT_CREATION,
            'amount_bz_minor' => 0,
            'balance_before_bz_minor' => $balance,
            'balance_after_bz_minor' => $balance,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'reference' => $this->reference('BLEYDPH'),
            'notes' => $notes ?? 'Free creation credit used.',
        ]);
    }

    public function transferTournamentRegistrationFee(
        User $payer,
        User $recipient,
        int $amountMinor,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null,
        ?int $initiatingProfileId = null
    ): void {
        if ($amountMinor <= 0) {
            return;
        }

        if ((int) $payer->id === (int) $recipient->id) {
            $this->recordSelfRegistrationTransfer(
                user: $payer,
                amountMinor: $amountMinor,
                sourceType: $sourceType,
                sourceId: $sourceId,
                notes: $notes,
                initiatingProfileId: $initiatingProfileId,
            );

            return;
        }

        DB::transaction(function () use ($payer, $recipient, $amountMinor, $sourceType, $sourceId, $notes, $initiatingProfileId): void {
            $walletIds = collect([$payer->id, $recipient->id])->unique()->sort()->values();
            $wallets = Wallet::query()
                ->whereIn('user_id', $walletIds)
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            $payerWallet = $wallets->get($payer->id) ?? $this->walletFor($payer);
            $recipientWallet = $wallets->get($recipient->id) ?? $this->walletFor($recipient);

            if ($payerWallet->balance_bz_minor < $amountMinor) {
                throw ValidationException::withMessages([
                    'wallet' => ['Insufficient BLEYDZ balance for this tournament registration.'],
                ]);
            }

            $payerBefore = $payerWallet->balance_bz_minor;
            $payerAfter = $payerBefore - $amountMinor;
            $recipientBefore = $recipientWallet->balance_bz_minor;
            $recipientAfter = $recipientBefore + $amountMinor;

            $payerWallet->balance_bz_minor = $payerAfter;
            $payerWallet->save();

            $recipientWallet->balance_bz_minor = $recipientAfter;
            $recipientWallet->save();

            $payerReference = $this->reference('BLEYDPH');
            $recipientReference = $this->reference('BLEYDPH');

            WalletTransaction::query()->create([
                'wallet_id' => $payerWallet->id,
                'user_id' => $payer->id,
                'actor_user_id' => $payer->id,
                'player_profile_id' => $initiatingProfileId,
                'type' => WalletTransaction::TYPE_DEBIT,
                'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $payerBefore,
                'balance_after_bz_minor' => $payerAfter,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $payerReference,
                'notes' => $notes ?? 'Tournament registration fee paid.',
            ]);

            WalletTransaction::query()->create([
                'wallet_id' => $recipientWallet->id,
                'user_id' => $recipient->id,
                'actor_user_id' => $payer->id,
                'player_profile_id' => $initiatingProfileId,
                'type' => WalletTransaction::TYPE_CREDIT,
                'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $recipientBefore,
                'balance_after_bz_minor' => $recipientAfter,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $recipientReference,
                'notes' => $notes ?? 'Tournament registration fee received.',
            ]);
        });
    }

    /**
     * Record a paired, net-zero registration transfer when the payer and recipient are the
     * same account (e.g. an organizer joining their own paid tournament, or a child of the
     * organizer joining). The wallet balance is intentionally unchanged, but both legs are
     * persisted so the join — or its refund — is always traceable rather than silently skipped.
     */
    private function recordSelfRegistrationTransfer(
        User $user,
        int $amountMinor,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null,
        string $category = WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
        ?string $debitNotes = null,
        ?string $creditNotes = null,
        ?int $initiatingProfileId = null
    ): void {
        DB::transaction(function () use ($user, $amountMinor, $sourceType, $sourceId, $notes, $category, $debitNotes, $creditNotes, $initiatingProfileId): void {
            $wallet = Wallet::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first() ?? $this->walletFor($user);

            $balance = $wallet->balance_bz_minor;

            WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'user_id' => $user->id,
                'actor_user_id' => $user->id,
                'player_profile_id' => $initiatingProfileId,
                'type' => WalletTransaction::TYPE_DEBIT,
                'category' => $category,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $balance,
                'balance_after_bz_minor' => $balance,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $this->reference('BLEYDPH'),
                'notes' => $debitNotes ?? $notes ?? 'Tournament registration fee (self-join, net zero).',
            ]);

            WalletTransaction::query()->create([
                'wallet_id' => $wallet->id,
                'user_id' => $user->id,
                'actor_user_id' => $user->id,
                'player_profile_id' => $initiatingProfileId,
                'type' => WalletTransaction::TYPE_CREDIT,
                'category' => $category,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $balance,
                'balance_after_bz_minor' => $balance,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $this->reference('BLEYDPH'),
                'notes' => $creditNotes ?? $notes ?? 'Tournament registration fee received (self-join, net zero).',
            ]);
        });
    }

    /**
     * Reverse a tournament registration charge (PRD-13). Credits the account that originally
     * paid and debits the account that received the fee — the inverse of
     * transferTournamentRegistrationFee. A self-join (payer === recipient) reverses as a
     * net-zero pair. Callers resolve the amount from the original debit so an uncharged join
     * refunds nothing.
     */
    public function refundTournamentRegistrationFee(
        User $originalPayer,
        User $originalRecipient,
        int $amountMinor,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $notes = null
    ): void {
        if ($amountMinor <= 0) {
            return;
        }

        if ((int) $originalPayer->id === (int) $originalRecipient->id) {
            $this->recordSelfRegistrationTransfer(
                user: $originalPayer,
                amountMinor: $amountMinor,
                sourceType: $sourceType,
                sourceId: $sourceId,
                notes: $notes,
                category: WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
                debitNotes: 'Tournament registration refund clawback (self-join, net zero).',
                creditNotes: $notes ?? 'Tournament registration refund (self-join, net zero).',
            );

            return;
        }

        DB::transaction(function () use ($originalPayer, $originalRecipient, $amountMinor, $sourceType, $sourceId, $notes): void {
            $walletIds = collect([$originalPayer->id, $originalRecipient->id])->unique()->sort()->values();
            $wallets = Wallet::query()
                ->whereIn('user_id', $walletIds)
                ->orderBy('user_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            $refundToWallet = $wallets->get($originalPayer->id) ?? $this->walletFor($originalPayer);
            $clawbackWallet = $wallets->get($originalRecipient->id) ?? $this->walletFor($originalRecipient);

            if ($clawbackWallet->balance_bz_minor < $amountMinor) {
                throw ValidationException::withMessages([
                    'wallet' => ['Organizer balance is insufficient to refund this tournament registration.'],
                ]);
            }

            $refundToBefore = $refundToWallet->balance_bz_minor;
            $refundToAfter = $refundToBefore + $amountMinor;
            $clawbackBefore = $clawbackWallet->balance_bz_minor;
            $clawbackAfter = $clawbackBefore - $amountMinor;

            $refundToWallet->balance_bz_minor = $refundToAfter;
            $refundToWallet->save();

            $clawbackWallet->balance_bz_minor = $clawbackAfter;
            $clawbackWallet->save();

            WalletTransaction::query()->create([
                'wallet_id' => $refundToWallet->id,
                'user_id' => $originalPayer->id,
                'actor_user_id' => $originalPayer->id,
                'type' => WalletTransaction::TYPE_CREDIT,
                'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $refundToBefore,
                'balance_after_bz_minor' => $refundToAfter,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $this->reference('BLEYDPH'),
                'notes' => $notes ?? 'Tournament registration refund.',
            ]);

            WalletTransaction::query()->create([
                'wallet_id' => $clawbackWallet->id,
                'user_id' => $originalRecipient->id,
                'actor_user_id' => $originalPayer->id,
                'type' => WalletTransaction::TYPE_DEBIT,
                'category' => WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $clawbackBefore,
                'balance_after_bz_minor' => $clawbackAfter,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reference' => $this->reference('BLEYDPH'),
                'notes' => 'Tournament registration refund clawback.',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createWithdrawal(User $actor, array $payload): WalletWithdrawalRequest
    {
        $amountMinor = WalletMoney::decimalToMinor($payload['amount_bz']);

        if ($amountMinor <= 0) {
            throw ValidationException::withMessages([
                'amount_bz' => ['Withdrawal amount must be greater than zero.'],
            ]);
        }

        // PRD-21: enforce the admin-configurable minimum withdrawal (authoritative server-side).
        $minimumWithdrawalMinor = $this->minimumWithdrawalBzMinor();
        if ($amountMinor < $minimumWithdrawalMinor) {
            throw ValidationException::withMessages([
                'amount_bz' => ['Minimum withdrawal amount is '.WalletMoney::minorToDecimal($minimumWithdrawalMinor).' BZ.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $payload, $amountMinor): WalletWithdrawalRequest {
            $wallet = $this->walletFor($actor);
            $lockedWallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            // PRD-38: the request holds (debits) the funds immediately, so the guard is against
            // the real balance — pending holds have already left the balance.
            if ($amountMinor > $lockedWallet->balance_bz_minor) {
                throw ValidationException::withMessages([
                    'amount_bz' => ['Insufficient available BLEYDZ balance.'],
                ]);
            }

            $feeRate = $this->withdrawalFeeRatePercent();
            $feeMinor = (int) round($amountMinor * ($feeRate / 100));
            $netMinor = max(0, $amountMinor - $feeMinor);

            $withdrawal = WalletWithdrawalRequest::query()->create([
                'user_id' => $actor->id,
                'wallet_id' => $lockedWallet->id,
                'amount_bz_minor' => $amountMinor,
                'fee_rate_percent' => $feeRate,
                'fee_bz_minor' => $feeMinor,
                'net_bz_minor' => $netMinor,
                'bank_name' => $payload['bank_name'],
                'account_name' => $payload['account_name'],
                'account_number' => $payload['account_number'],
                'user_notes' => $payload['user_notes'] ?? null,
                'status' => WalletWithdrawalRequest::STATUS_PENDING,
                'processing_due_at' => now()->addDay(),
            ]);

            // PRD-38: hold the funds — debit the balance now and record the ledger leg.
            $before = $lockedWallet->balance_bz_minor;
            $after = $before - $amountMinor;
            $lockedWallet->balance_bz_minor = $after;
            $lockedWallet->save();

            WalletTransaction::query()->create([
                'wallet_id' => $lockedWallet->id,
                'user_id' => $actor->id,
                'actor_user_id' => $actor->id,
                'type' => WalletTransaction::TYPE_DEBIT,
                'category' => WalletTransaction::CATEGORY_WITHDRAWAL_HOLD,
                'amount_bz_minor' => $amountMinor,
                'balance_before_bz_minor' => $before,
                'balance_after_bz_minor' => $after,
                'source_type' => WalletWithdrawalRequest::class,
                'source_id' => $withdrawal->id,
                'reference' => $this->reference('WDR'),
                'notes' => $payload['user_notes'] ?? null,
            ]);

            return $withdrawal->fresh(['user', 'reviewedByUser']);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateWithdrawalsForUser(User $actor, array $filters): LengthAwarePaginator
    {
        return WalletWithdrawalRequest::query()
            ->with(['reviewedByUser'])
            ->where('user_id', $actor->id)
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateWithdrawalsForAdmin(User $actor, array $filters): LengthAwarePaginator
    {
        $this->ensureAdmin($actor);

        return WalletWithdrawalRequest::query()
            ->with(['user', 'reviewedByUser'])
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['user_id']), fn ($query) => $query->where('user_id', (int) $filters['user_id']))
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateTransactionsForUser(User $actor, array $filters): LengthAwarePaginator
    {
        return WalletTransaction::query()
            ->where('user_id', $actor->id)
            ->with($this->transactionContextEagerLoads())
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * Eager-load the relations WalletTransactionResource resolves (PRD-16) so listings avoid
     * N+1: the actor, the wallet owner, and the polymorphic source — resolving the tournament
     * one hop through TournamentPlayer for registration rows.
     *
     * @return array<int|string, mixed>
     */
    public function transactionContextEagerLoads(): array
    {
        return [
            'actorUser',
            'user',
            // PRD-29: initiating child profile for child-attributed rows.
            'playerProfile',
            'source' => function ($morphTo): void {
                $morphTo->morphWith([TournamentPlayer::class => ['tournament']]);
            },
        ];
    }

    /**
     * Admin-wide transactions ledger (PRD-02): all users' wallet transactions, filterable by
     * category / type / user / reference / date range. Enriched + eager-loaded for traceability.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateTransactionsForAdmin(User $actor, array $filters): LengthAwarePaginator
    {
        $this->ensureAdmin($actor);

        $query = WalletTransaction::query()
            ->with($this->transactionContextEagerLoads());

        if (isset($filters['category'])) {
            $query->where('category', (string) $filters['category']);
        }
        if (isset($filters['type'])) {
            $query->where('type', (string) $filters['type']);
        }
        if (isset($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }
        if (isset($filters['reference'])) {
            $query->where('reference', (string) $filters['reference']);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['search'])).'%';

            $query->where(function ($inner) use ($like): void {
                $inner
                    ->whereHas('user', function ($ownerQuery) use ($like): void {
                        $ownerQuery
                            ->where('blader_name', 'like', $like)
                            ->orWhere('email', 'like', $like);
                    })
                    ->orWhereHas('actorUser', function ($actorQuery) use ($like): void {
                        $actorQuery
                            ->where('blader_name', 'like', $like)
                            ->orWhere('email', 'like', $like);
                    })
                    ->orWhereHas('playerProfile', function ($profileQuery) use ($like): void {
                        $profileQuery->where('blader_name', 'like', $like);
                    });
            });
        }
        if (isset($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        return $query
            ->orderByDesc('id')
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 25), 100)));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createTopUpCheckout(User $actor, array $payload): WalletTopUp
    {
        $amountPhpMinor = WalletMoney::decimalToMinor($payload['amount_php']);
        $idempotencyKey = trim((string) $payload['idempotency_key']);
        $minimumTopUpPhpMinor = $this->minimumTopUpPhpMinor();

        if ($amountPhpMinor < $minimumTopUpPhpMinor) {
            throw ValidationException::withMessages([
                'amount_php' => [
                    'Top-up amount must be at least PHP '.WalletMoney::minorToDecimal($minimumTopUpPhpMinor).'.',
                ],
            ]);
        }

        $wallet = $this->walletFor($actor);
        $reference = $this->reference('BLEYDPH');
        $now = now();

        $topUp = DB::transaction(function () use ($actor, $wallet, $amountPhpMinor, $idempotencyKey, $reference, $now): WalletTopUp {
            WalletTopUp::query()->insertOrIgnore([
                'user_id' => $actor->id,
                'wallet_id' => $wallet->id,
                'amount_php_minor' => $amountPhpMinor,
                'amount_bz_minor' => $amountPhpMinor,
                'status' => WalletTopUp::STATUS_PENDING,
                'reference' => $reference,
                'provider' => 'paymongo',
                'idempotency_key' => $idempotencyKey,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $lockedTopUp = WalletTopUp::query()
                ->where('user_id', $actor->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedTopUp->amount_php_minor !== $amountPhpMinor) {
                throw ValidationException::withMessages([
                    'idempotency_key' => ['This idempotency key was already used for a different top-up amount.'],
                ]);
            }

            return $lockedTopUp->load(['user', 'wallet']);
        });

        if ($topUp->status === WalletTopUp::STATUS_PAID || trim((string) $topUp->checkout_url) !== '') {
            return $topUp;
        }

        if ($topUp->status !== WalletTopUp::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['This top-up attempt is already closed. Start a new attempt with a new idempotency key.'],
            ]);
        }

        try {
            $response = $this->payMongoService->createCheckoutSession([
                'line_items' => [[
                    'currency' => 'PHP',
                    'amount' => $amountPhpMinor,
                    'name' => 'BLEYDZ Top-Up',
                    'quantity' => 1,
                ]],
                'payment_method_types' => $this->payMongoTopUpPaymentMethods(),
                'success_url' => rtrim((string) config('app.frontend_url'), '/').'/wallet?topup=success&reference='.$topUp->reference,
                'cancel_url' => rtrim((string) config('app.frontend_url'), '/').'/wallet?topup=cancelled&reference='.$topUp->reference,
                'reference_number' => $topUp->reference,
                'description' => 'BLEYDZ wallet top-up',
                'metadata' => [
                    'reference' => $topUp->reference,
                    'wallet_top_up_id' => $topUp->id,
                    'user_id' => $actor->id,
                ],
            ], $idempotencyKey);
        } catch (ValidationException $exception) {
            DB::transaction(function () use ($topUp, $exception): void {
                $lockedTopUp = WalletTopUp::query()->whereKey($topUp->id)->lockForUpdate()->firstOrFail();

                if ($lockedTopUp->status !== WalletTopUp::STATUS_PAID) {
                    $lockedTopUp->update([
                        'status' => WalletTopUp::STATUS_FAILED,
                        'provider_payload' => ['error' => $exception->errors()],
                    ]);
                }
            });

            throw $exception;
        }

        $attributes = (array) ($response['data']['attributes'] ?? []);
        $providerCheckoutId = trim((string) ($response['data']['id'] ?? ''));
        $checkoutUrl = trim((string) ($attributes['checkout_url'] ?? ''));

        if ($providerCheckoutId === '' || $checkoutUrl === '') {
            throw new RuntimeException('PayMongo returned an incomplete checkout session response.');
        }

        $topUp = DB::transaction(function () use ($topUp, $providerCheckoutId, $checkoutUrl, $response): WalletTopUp {
            $lockedTopUp = WalletTopUp::query()->whereKey($topUp->id)->lockForUpdate()->firstOrFail();

            if (
                trim((string) $lockedTopUp->provider_checkout_id) !== ''
                && $lockedTopUp->provider_checkout_id !== $providerCheckoutId
            ) {
                throw new RuntimeException('PayMongo returned a different checkout for the same idempotency key.');
            }

            $lockedTopUp->provider_checkout_id = $providerCheckoutId;
            $lockedTopUp->checkout_url = $checkoutUrl;
            if ($lockedTopUp->status !== WalletTopUp::STATUS_PAID) {
                $lockedTopUp->provider_payload = $response;
            }
            $lockedTopUp->save();

            return $lockedTopUp->load(['user', 'wallet']);
        });

        return $topUp;
    }

    /**
     * @return array<int, string>
     */
    private function payMongoTopUpPaymentMethods(): array
    {
        $methods = config('services.paymongo.top_up_payment_methods', ['gcash', 'maya', 'qrph']);

        if (! is_array($methods)) {
            return ['gcash', 'maya', 'qrph'];
        }

        $normalized = array_values(array_filter(array_map(
            static fn ($method): string => trim((string) $method),
            $methods
        )));

        return $normalized === [] ? ['gcash', 'maya', 'qrph'] : $normalized;
    }

    private function walletSettingValue(string $key): ?string
    {
        return WalletSetting::query()
            ->where('key', $key)
            ->value('value');
    }

    private function configuredMinimumTopUpPhpMinor(): int
    {
        $configured = WalletMoney::decimalToMinor((string) config('wallet.minimum_top_up_php', self::DEFAULT_MINIMUM_TOP_UP_PHP));

        return $configured > 0
            ? $configured
            : WalletMoney::decimalToMinor(self::DEFAULT_MINIMUM_TOP_UP_PHP);
    }

    private function updateWalletSetting(string $key, string $value): WalletSetting
    {
        return WalletSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function processPayMongoWebhookEvent(string $rawBody, array $payload): void
    {
        $eventId = $this->payMongoWebhookEventId($rawBody, $payload);
        $eventType = (string) data_get($payload, 'data.attributes.type', data_get($payload, 'data.type', data_get($payload, 'type', '')));

        try {
            DB::transaction(function () use ($eventId, $eventType, $payload): void {
                $now = now();
                PayMongoWebhookEvent::query()->insertOrIgnore([
                    'event_id' => $eventId,
                    'event_type' => $eventType !== '' ? $eventType : null,
                    'status' => PayMongoWebhookEvent::STATUS_PENDING,
                    'attempts' => 0,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $event = PayMongoWebhookEvent::query()
                    ->where('event_id', $eventId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($event->status === PayMongoWebhookEvent::STATUS_PROCESSED) {
                    return;
                }

                $event->attempts++;
                $event->payload = $payload;
                $event->last_error = null;
                $event->save();

                $this->processPayMongoWebhook($payload);

                $event->status = PayMongoWebhookEvent::STATUS_PROCESSED;
                $event->processed_at = now();
                $event->save();
            });
        } catch (Throwable $exception) {
            DB::transaction(function () use ($eventId, $eventType, $payload, $exception): void {
                $event = PayMongoWebhookEvent::query()
                    ->firstOrNew(['event_id' => $eventId]);
                $event->event_type = $eventType !== '' ? $eventType : null;
                $event->status = PayMongoWebhookEvent::STATUS_FAILED;
                $event->attempts = max(1, (int) $event->attempts + 1);
                $event->payload = $payload;
                $event->last_error = Str::limit($exception->getMessage(), 2000, '');
                $event->processed_at = null;
                $event->save();
            });

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processPayMongoWebhook(array $payload): void
    {
        $checkoutResource = $this->checkoutSessionResourceFromWebhookPayload($payload);
        $eventType = (string) data_get($payload, 'data.attributes.type', data_get($payload, 'data.type', data_get($payload, 'type', '')));
        $checkoutStatus = (string) data_get(
            $checkoutResource,
            'attributes.status',
            data_get($checkoutResource, 'status', data_get($payload, 'status', ''))
        );
        $checkoutPaidAt = data_get($checkoutResource, 'attributes.paid_at', data_get($checkoutResource, 'paid_at', data_get($payload, 'paid_at', null)));

        if ($eventType === '') {
            $eventType = (string) data_get($checkoutResource, 'attributes.type', data_get($checkoutResource, 'type', data_get($payload, 'type', '')));
        }

        if ($eventType === '' && ($checkoutStatus !== '' || $checkoutPaidAt !== null)) {
            $eventType = 'checkout_session';
        }

        logger()->debug('PayMongo webhook parsed', [
            'event_type' => $eventType,
            'checkout_id' => (string) data_get($checkoutResource, 'id', ''),
            'reference_number' => (string) data_get($checkoutResource, 'attributes.reference_number', data_get($checkoutResource, 'metadata.reference', '')),
            'paid_at' => $checkoutPaidAt,
            'status' => $checkoutStatus,
        ]);

        $isPaid = $eventType === 'checkout_session.payment.paid'
            || ($eventType === 'checkout_session' && ($checkoutStatus === 'succeeded' || $checkoutPaidAt !== null));
        $terminalStatus = match ($eventType) {
            'checkout_session.expired' => WalletTopUp::STATUS_EXPIRED,
            'checkout_session.payment.cancelled' => WalletTopUp::STATUS_CANCELLED,
            'checkout_session.payment.failed' => WalletTopUp::STATUS_FAILED,
            default => match ($checkoutStatus) {
                'expired' => WalletTopUp::STATUS_EXPIRED,
                'cancelled' => WalletTopUp::STATUS_CANCELLED,
                'failed' => WalletTopUp::STATUS_FAILED,
                default => null,
            },
        };

        if (! $isPaid && $terminalStatus === null) {
            return;
        }

        $checkoutTopUp = $this->findTopUpFromWebhookPayload($payload, $checkoutResource);

        if (! $checkoutTopUp) {
            logger()->warning('PayMongo webhook could not be matched to a top-up', [
                'event_type' => $eventType,
                'checkout_id' => (string) data_get($checkoutResource, 'id', ''),
                'reference_number' => (string) data_get($checkoutResource, 'attributes.reference_number', data_get($checkoutResource, 'metadata.reference', '')),
            ]);

            throw new RuntimeException('PayMongo webhook could not be matched to a local top-up.');
        }

        DB::transaction(function () use ($checkoutTopUp, $payload, $isPaid, $terminalStatus): void {
            $lockedTopUp = WalletTopUp::query()
                ->whereKey($checkoutTopUp->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($isPaid) {
                $this->markLockedTopUpPaid($lockedTopUp, $payload);

                return;
            }

            if ($lockedTopUp->status === WalletTopUp::STATUS_PAID) {
                return;
            }

            $lockedTopUp->status = $terminalStatus;
            $lockedTopUp->provider_payload = $payload;
            $lockedTopUp->save();
        });
    }

    /**
     * PRD-38: return funds held on a withdrawal request back to the wallet. Idempotent — only
     * refunds when a hold leg exists and no refund was recorded yet. Must run inside a DB
     * transaction; locks the wallet row before crediting.
     */
    private function refundHeldWithdrawal(WalletWithdrawalRequest $withdrawal, User $actor): void
    {
        $hasHold = WalletTransaction::query()
            ->where('source_type', WalletWithdrawalRequest::class)
            ->where('source_id', $withdrawal->id)
            ->where('category', WalletTransaction::CATEGORY_WITHDRAWAL_HOLD)
            ->exists();

        if (! $hasHold) {
            // Legacy request created before hold-on-request: nothing was debited, nothing to refund.
            return;
        }

        $alreadyRefunded = WalletTransaction::query()
            ->where('source_type', WalletWithdrawalRequest::class)
            ->where('source_id', $withdrawal->id)
            ->where('category', WalletTransaction::CATEGORY_WITHDRAWAL_REFUND)
            ->exists();

        if ($alreadyRefunded) {
            return;
        }

        $wallet = Wallet::query()->whereKey($withdrawal->wallet_id)->lockForUpdate()->firstOrFail();
        $before = $wallet->balance_bz_minor;
        $after = $before + $withdrawal->amount_bz_minor;
        $wallet->balance_bz_minor = $after;
        $wallet->save();

        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $withdrawal->user_id,
            'actor_user_id' => $actor->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_WITHDRAWAL_REFUND,
            'amount_bz_minor' => $withdrawal->amount_bz_minor,
            'balance_before_bz_minor' => $before,
            'balance_after_bz_minor' => $after,
            'source_type' => WalletWithdrawalRequest::class,
            'source_id' => $withdrawal->id,
            'reference' => $this->reference('WDR'),
            'notes' => 'Withdrawal declined — held funds returned.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function approveWithdrawal(
        User $actor,
        WalletWithdrawalRequest $withdrawal,
        array $payload,
        UploadedFile $receipt
    ): WalletWithdrawalRequest {
        $this->ensureAdmin($actor);

        $processedWithdrawal = DB::transaction(function () use ($actor, $withdrawal, $payload, $receipt): WalletWithdrawalRequest {
            $lockedWithdrawal = WalletWithdrawalRequest::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedWithdrawal->status !== WalletWithdrawalRequest::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ['Only pending withdrawal requests can be approved.'],
                ]);
            }

            $wallet = Wallet::query()
                ->whereKey($lockedWithdrawal->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            $receiptPath = $receipt->store("wallet-withdrawal-receipts/{$lockedWithdrawal->id}", 'local');

            // PRD-38: the funds were already held (debited) when the request was created, so
            // approval must NOT debit again. Finalize the existing hold into the payout
            // withdrawal (single readable ledger row). Legacy requests made before the
            // hold-on-request model have no hold leg, so debit once here as a fallback.
            $hold = WalletTransaction::query()
                ->where('source_type', WalletWithdrawalRequest::class)
                ->where('source_id', $lockedWithdrawal->id)
                ->where('category', WalletTransaction::CATEGORY_WITHDRAWAL_HOLD)
                ->first();

            if ($hold !== null) {
                $hold->category = WalletTransaction::CATEGORY_WITHDRAWAL;
                if (($payload['admin_notes'] ?? null) !== null) {
                    $hold->notes = $payload['admin_notes'];
                }
                $hold->save();
            } else {
                if ($wallet->balance_bz_minor < $lockedWithdrawal->amount_bz_minor) {
                    throw ValidationException::withMessages([
                        'amount_bz' => ['Wallet balance is no longer sufficient for this withdrawal.'],
                    ]);
                }

                $before = $wallet->balance_bz_minor;
                $after = $before - $lockedWithdrawal->amount_bz_minor;
                $wallet->balance_bz_minor = $after;
                $wallet->save();

                WalletTransaction::query()->create([
                    'wallet_id' => $wallet->id,
                    'user_id' => $lockedWithdrawal->user_id,
                    'actor_user_id' => $actor->id,
                    'type' => WalletTransaction::TYPE_DEBIT,
                    'category' => WalletTransaction::CATEGORY_WITHDRAWAL,
                    'amount_bz_minor' => $lockedWithdrawal->amount_bz_minor,
                    'balance_before_bz_minor' => $before,
                    'balance_after_bz_minor' => $after,
                    'source_type' => WalletWithdrawalRequest::class,
                    'source_id' => $lockedWithdrawal->id,
                    'reference' => $this->reference('WDR'),
                    'notes' => $payload['admin_notes'] ?? null,
                ]);
            }

            $lockedWithdrawal->status = WalletWithdrawalRequest::STATUS_APPROVED;
            $lockedWithdrawal->reviewed_by_user_id = $actor->id;
            $lockedWithdrawal->reviewed_at = now();
            $lockedWithdrawal->processed_at = now();
            $lockedWithdrawal->payout_sender_name = $payload['payout_sender_name'] ?? null;
            $lockedWithdrawal->payout_sender_mobile = $payload['payout_sender_mobile'] ?? null;
            $lockedWithdrawal->payout_reference = $payload['payout_reference'];
            $lockedWithdrawal->payout_receipt_path = $receiptPath;
            $lockedWithdrawal->admin_notes = $payload['admin_notes'] ?? null;
            $lockedWithdrawal->rejection_reason = null;
            $lockedWithdrawal->save();

            return $lockedWithdrawal->fresh(['user', 'reviewedByUser']);
        });

        $processedWithdrawal->user?->notify(new WalletWithdrawalProcessedNotification($processedWithdrawal));

        return $processedWithdrawal;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function rejectWithdrawal(
        User $actor,
        WalletWithdrawalRequest $withdrawal,
        array $payload
    ): WalletWithdrawalRequest {
        $this->ensureAdmin($actor);

        $processedWithdrawal = DB::transaction(function () use ($actor, $withdrawal, $payload): WalletWithdrawalRequest {
            $lockedWithdrawal = WalletWithdrawalRequest::query()
                ->whereKey($withdrawal->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedWithdrawal->status !== WalletWithdrawalRequest::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => ['Only pending withdrawal requests can be rejected.'],
                ]);
            }

            // PRD-38: return the funds held when the request was created.
            $this->refundHeldWithdrawal($lockedWithdrawal, $actor);

            $lockedWithdrawal->status = WalletWithdrawalRequest::STATUS_REJECTED;
            $lockedWithdrawal->reviewed_by_user_id = $actor->id;
            $lockedWithdrawal->reviewed_at = now();
            $lockedWithdrawal->processed_at = now();
            $lockedWithdrawal->rejection_reason = $payload['rejection_reason'];
            $lockedWithdrawal->admin_notes = $payload['rejection_reason'];
            $lockedWithdrawal->save();

            return $lockedWithdrawal->fresh(['user', 'reviewedByUser']);
        });

        $processedWithdrawal->user?->notify(new WalletWithdrawalProcessedNotification($processedWithdrawal));

        return $processedWithdrawal;
    }

    public function canViewWithdrawalReceipt(User $actor, WalletWithdrawalRequest $withdrawal): bool
    {
        return (int) $actor->id === (int) $withdrawal->user_id || $actor->hasRole('admin');
    }

    public function receiptResponse(User $actor, WalletWithdrawalRequest $withdrawal)
    {
        abort_if(! $this->canViewWithdrawalReceipt($actor, $withdrawal), Response::HTTP_FORBIDDEN);
        abort_if(! $withdrawal->payout_receipt_path, Response::HTTP_NOT_FOUND);
        abort_if(! Storage::disk('local')->exists($withdrawal->payout_receipt_path), Response::HTTP_NOT_FOUND);

        return Storage::disk('local')->response($withdrawal->payout_receipt_path);
    }

    /**
     * @return array<string, int|string>
     */
    public function overviewForAdmin(User $actor): array
    {
        $this->ensureAdmin($actor);

        $pendingWithdrawalMinor = (int) WalletWithdrawalRequest::query()
            ->where('status', WalletWithdrawalRequest::STATUS_PENDING)
            ->sum('amount_bz_minor');
        $approvedWithdrawalMinor = (int) WalletWithdrawalRequest::query()
            ->where('status', WalletWithdrawalRequest::STATUS_APPROVED)
            ->sum('amount_bz_minor');
        $approvedWithdrawalNetMinor = (int) WalletWithdrawalRequest::query()
            ->where('status', WalletWithdrawalRequest::STATUS_APPROVED)
            ->sum('net_bz_minor');
        $feesEarnedMinor = (int) WalletWithdrawalRequest::query()
            ->where('status', WalletWithdrawalRequest::STATUS_APPROVED)
            ->sum('fee_bz_minor');
        $paidTopUpPhpMinor = (int) WalletTopUp::query()
            ->where('status', WalletTopUp::STATUS_PAID)
            ->sum('amount_php_minor');
        $paidTopUpBzMinor = (int) WalletTopUp::query()
            ->where('status', WalletTopUp::STATUS_PAID)
            ->sum('amount_bz_minor');
        // PRD-02: incoming BZ collected for tournament creation (organizer debits) and
        // registration (amounts credited to organizers).
        $creationCollectedMinor = (int) WalletTransaction::query()
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_CREATION)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->sum('amount_bz_minor');
        $registrationCollectedMinor = (int) WalletTransaction::query()
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->sum('amount_bz_minor');

        return [
            'wallets_total' => Wallet::query()->count(),
            'pending_withdrawals_count' => WalletWithdrawalRequest::query()
                ->where('status', WalletWithdrawalRequest::STATUS_PENDING)
                ->count(),
            'pending_withdrawals_bz' => WalletMoney::minorToDecimal($pendingWithdrawalMinor),
            'approved_withdrawals_bz' => WalletMoney::minorToDecimal($approvedWithdrawalMinor),
            'approved_withdrawals_net_bz' => WalletMoney::minorToDecimal($approvedWithdrawalNetMinor),
            'withdrawal_fees_earned_bz' => WalletMoney::minorToDecimal($feesEarnedMinor),
            'paid_topups_php' => WalletMoney::minorToDecimal($paidTopUpPhpMinor),
            'paid_topups_bz' => WalletMoney::minorToDecimal($paidTopUpBzMinor),
            'tournament_creation_collected_bz' => WalletMoney::minorToDecimal($creationCollectedMinor),
            'tournament_registration_collected_bz' => WalletMoney::minorToDecimal($registrationCollectedMinor),
            'treasury_cash_in_php' => WalletMoney::minorToDecimal($paidTopUpPhpMinor),
            'treasury_cash_out_php' => WalletMoney::minorToDecimal($approvedWithdrawalNetMinor),
            'treasury_balance_php' => WalletMoney::minorToDecimal($paidTopUpPhpMinor - $approvedWithdrawalNetMinor),
        ];
    }

    private function ensureAdmin(User $actor): void
    {
        abort_if(! $actor->hasRole('admin'), Response::HTTP_FORBIDDEN, 'Only admins can manage wallet transactions.');
    }

    private function reference(string $prefix): string
    {
        do {
            $reference = $prefix.'-'.Str::upper(Str::random(8));
        } while (
            WalletTransaction::query()->where('reference', $reference)->exists()
            || WalletTopUp::query()->where('reference', $reference)->exists()
        );

        return $reference;
    }

    /**
     * The caller must hold a row lock on the top-up inside a database transaction.
     *
     * @param  array<string, mixed>  $payload
     */
    private function markLockedTopUpPaid(WalletTopUp $lockedTopUp, array $payload): void
    {
        $checkoutResource = $this->checkoutSessionResourceFromWebhookPayload($payload);

        if ($lockedTopUp->status === WalletTopUp::STATUS_PAID) {
            $lockedTopUp->provider_payload = $payload;
            $lockedTopUp->save();

            return;
        }

        $wallet = Wallet::query()
            ->whereKey($lockedTopUp->wallet_id)
            ->lockForUpdate()
            ->firstOrFail();

        $before = $wallet->balance_bz_minor;
        $after = $before + $lockedTopUp->amount_bz_minor;

        $wallet->balance_bz_minor = $after;
        $wallet->save();

        WalletTransaction::query()->create([
            'wallet_id' => $wallet->id,
            'user_id' => $lockedTopUp->user_id,
            'actor_user_id' => null,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOP_UP,
            'amount_bz_minor' => $lockedTopUp->amount_bz_minor,
            'balance_before_bz_minor' => $before,
            'balance_after_bz_minor' => $after,
            'source_type' => WalletTopUp::class,
            'source_id' => $lockedTopUp->id,
            'reference' => $this->reference('BLEYDPH'),
            'notes' => 'PayMongo top-up credited.',
        ]);

        $lockedTopUp->status = WalletTopUp::STATUS_PAID;
        $lockedTopUp->paid_at = now();
        $lockedTopUp->provider_payload = $payload;
        $lockedTopUp->provider_payment_id = (string) (
            data_get($checkoutResource, 'attributes.payments.0.id')
            ?? data_get($checkoutResource, 'attributes.payment_intent.payments.0.id')
            ?? data_get($checkoutResource, 'payments.0.id')
            ?? data_get($checkoutResource, 'attributes.data.id')
            ?? data_get($checkoutResource, 'data.id')
            ?? data_get($payload, 'data.attributes.data.id')
            ?? data_get($payload, 'data.attributes.data.attributes.payment_id')
            ?? data_get($payload, 'data.attributes.data.attributes.payment_intent.id')
            ?? ''
        );
        if ($lockedTopUp->provider_payment_id === '') {
            $lockedTopUp->provider_payment_id = (string) (
                data_get($payload, 'data.attributes.payments.0.id')
                ?? data_get($payload, 'data.attributes.payment_intent.payments.0.id')
                ?? data_get($payload, 'attributes.payments.0.id')
                ?? data_get($payload, 'attributes.payment_intent.payments.0.id')
                ?? data_get($payload, 'data.payments.0.id')
                ?? data_get($payload, 'payments.0.id')
                ?? ''
            );
        }
        $lockedTopUp->save();

        logger()->info('PayMongo top-up credited', [
            'top_up_id' => $lockedTopUp->id,
            'reference' => $lockedTopUp->reference,
            'checkout_id' => $lockedTopUp->provider_checkout_id,
            'payment_id' => $lockedTopUp->provider_payment_id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payMongoWebhookEventId(string $rawBody, array $payload): string
    {
        $candidateEventId = data_get($payload, 'data.id');
        $resourceType = data_get($payload, 'data.type');

        if (
            is_string($candidateEventId)
            && $candidateEventId !== ''
            && ($resourceType === 'event' || str_starts_with($candidateEventId, 'evt_'))
        ) {
            return $candidateEventId;
        }

        return 'payload_'.hash('sha256', $rawBody);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function checkoutSessionResourceFromWebhookPayload(array $payload): array
    {
        $resource = data_get($payload, 'data');
        if (! is_array($resource)) {
            return $payload;
        }

        $checkoutSession = data_get($resource, 'attributes.data');
        if (is_array($checkoutSession)) {
            return $checkoutSession;
        }

        $checkoutSession = data_get($resource, 'data');
        if (is_array($checkoutSession)) {
            return $checkoutSession;
        }

        return $resource;
    }

    private function findTopUpFromWebhookPayload(array $payload, ?array $checkoutResource = null): ?WalletTopUp
    {
        $checkoutResource ??= $this->checkoutSessionResourceFromWebhookPayload($payload);

        $candidateWalletTopUpId = $this->findStringValue($checkoutResource, 'wallet_top_up_id')
            ?? $this->findStringValue($payload, 'wallet_top_up_id');
        $candidateReference = data_get($checkoutResource, 'attributes.reference_number')
            ?? data_get($checkoutResource, 'attributes.reference')
            ?? data_get($checkoutResource, 'metadata.reference')
            ?? $this->findStringValue($payload, 'reference_number')
            ?? $this->findStringValue($payload, 'reference');
        $candidateCheckoutIds = array_values(array_unique(array_filter([
            data_get($checkoutResource, 'id'),
            data_get($checkoutResource, 'attributes.id'),
            data_get($checkoutResource, 'attributes.data.id'),
            data_get($checkoutResource, 'attributes.data.attributes.id'),
            $this->findStringValue($payload, 'checkout_session_id'),
            $this->findStringValue($payload, 'checkout_session'),
            $this->findDirectStringValue($payload, ['data', 'id']),
            $this->findDirectStringValue($payload, ['data', 'attributes', 'id']),
        ], static fn (mixed $value): bool => is_string($value) && $value !== '')));
        $candidatePaymentId = $this->findStringValue($payload, 'payment_id')
            ?? $this->findStringValue($payload, 'payment_intent_id')
            ?? data_get($checkoutResource, 'attributes.payment_intent.id')
            ?? data_get($checkoutResource, 'payment_intent.id');

        if ($candidateWalletTopUpId !== null) {
            $topUp = WalletTopUp::query()->whereKey((int) $candidateWalletTopUpId)->first();
            if ($topUp) {
                return $topUp;
            }
        }

        foreach ($candidateCheckoutIds as $candidateCheckoutId) {
            $topUp = WalletTopUp::query()->where('provider_checkout_id', $candidateCheckoutId)->first();
            if ($topUp) {
                return $topUp;
            }
        }

        if ($candidatePaymentId !== null) {
            $topUp = WalletTopUp::query()->where('provider_payment_id', $candidatePaymentId)->first();
            if ($topUp) {
                return $topUp;
            }
        }

        if ($candidateReference !== null) {
            return WalletTopUp::query()->where('reference', $candidateReference)->first();
        }

        return null;
    }

    /**
     * @param  array<int, string>  $path
     */
    private function findDirectStringValue(array $payload, array $path): ?string
    {
        $current = $payload;

        foreach ($path as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        return is_string($current) && $current !== '' ? $current : null;
    }

    private function findStringValue(array $payload, string $needle): ?string
    {
        $queue = [$payload];

        while ($queue !== []) {
            $current = array_pop($queue);
            if (! is_array($current)) {
                continue;
            }

            foreach ($current as $key => $value) {
                if ($key === $needle && (is_string($value) || is_int($value)) && (string) $value !== '') {
                    return (string) $value;
                }

                if (is_array($value)) {
                    $queue[] = $value;
                }
            }
        }

        return null;
    }
}
