<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class WalletTransaction extends Model
{
    public const TYPE_CREDIT = 'credit';

    public const TYPE_DEBIT = 'debit';

    public const CATEGORY_TOP_UP = 'top_up';

    public const CATEGORY_WITHDRAWAL = 'withdrawal';

    public const CATEGORY_TOURNAMENT_CREATION = 'tournament_creation';

    public const CATEGORY_TOURNAMENT_REGISTRATION = 'tournament_registration';

    public const CATEGORY_TOURNAMENT_REGISTRATION_REFUND = 'tournament_registration_refund';

    // PRD-38: withdrawal funds are held (debited) on request; refunded if the request is declined.
    public const CATEGORY_WITHDRAWAL_HOLD = 'withdrawal_hold';

    public const CATEGORY_WITHDRAWAL_REFUND = 'withdrawal_refund';

    // PRD-30: admin manually credits/debits a player's wallet (comps, corrections, promos).
    public const CATEGORY_MANUAL_ADJUSTMENT = 'manual_adjustment';

    protected $fillable = [
        'wallet_id',
        'user_id',
        'actor_user_id',
        'player_profile_id',
        'type',
        'category',
        'amount_bz_minor',
        'balance_before_bz_minor',
        'balance_after_bz_minor',
        'source_type',
        'source_id',
        'reference',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_bz_minor' => 'integer',
            'balance_before_bz_minor' => 'integer',
            'balance_after_bz_minor' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * PRD-29: the profile that initiated a child-attributed charge (null for parent/adult-initiated
     * rows). Only its blader_name is surfaced — the wallet stays the parent's (PRD-10).
     */
    public function playerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
