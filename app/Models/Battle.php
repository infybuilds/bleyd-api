<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Battle extends Model
{
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'winner_validated' => 'boolean',
            'challenger_validated' => 'boolean',
            'result_conflict_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function playerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class, 'player_profile_id');
    }

    public function challenger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'challenger_id');
    }

    public function challengerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class, 'challenger_profile_id');
    }

    public function winnerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_user_id');
    }

    public function winnerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class, 'winner_profile_id');
    }

    public function loserUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'loser_user_id');
    }

    public function loserProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class, 'loser_profile_id');
    }
}
