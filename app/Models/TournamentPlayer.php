<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class TournamentPlayer extends Model
{
    use HasFactory;

    // PRD-28: self-withdrawal lifecycle (request → organizer approve/decline).
    public const WITHDRAWAL_NONE = 'none';

    public const WITHDRAWAL_REQUESTED = 'requested';

    public const WITHDRAWAL_APPROVED = 'approved';

    public const WITHDRAWAL_DECLINED = 'declined';

    protected $fillable = [
        'tournament_id',
        'user_id',
        'player_profile_id',
        'category_id',
        'group_id',
        'seed',
        'status',
        'withdrawal_status',
        'withdrawal_requested_at',
        'withdrawal_reason',
        'withdrawal_reviewed_by',
        'withdrawal_reviewed_at',
        'wins',
        'losses',
        'draws',
        'column_num',
        'table_order',
        'group_number',
        'final_rank',
        'eliminated',
        'bracket',
        'double_mode',
        'double_win',
        'double_lose',
        'score',
        'checked_in_at',
        'checked_in_by',
        'payment_proof_path',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'double_win' => 'boolean',
            'double_lose' => 'boolean',
            'eliminated' => 'boolean',
            'score' => 'decimal:6',
            'checked_in_at' => 'datetime',
            'withdrawal_requested_at' => 'datetime',
            'withdrawal_reviewed_at' => 'datetime',
        ];
    }

    public function withdrawalReviewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawal_reviewed_by');
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function playerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class, 'player_profile_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TournamentCategory::class, 'category_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TournamentGroup::class, 'group_id');
    }

    public function checkedInByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    /**
     * PRD-34: wallet transactions tied to this entry (registration charge + any refund), used to
     * derive paid/refunded state for the bladers list without N+1 lookups.
     */
    public function walletTransactions(): MorphMany
    {
        return $this->morphMany(WalletTransaction::class, 'source');
    }

    public function groupMemberships(): HasMany
    {
        return $this->hasMany(TournamentGroupMember::class, 'player_id');
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(TournamentGroup::class, 'tournament_group_members', 'player_id', 'group_id');
    }

    public function matchesAsParticipant1(): HasMany
    {
        return $this->hasMany(TournamentMatch::class, 'participant1_id');
    }

    public function matchesAsParticipant2(): HasMany
    {
        return $this->hasMany(TournamentMatch::class, 'participant2_id');
    }

    public function wonMatches(): HasMany
    {
        return $this->hasMany(TournamentMatch::class, 'winner_player_id');
    }

    public function placements(): HasMany
    {
        return $this->hasMany(TournamentResult::class, 'participant_id');
    }
}
