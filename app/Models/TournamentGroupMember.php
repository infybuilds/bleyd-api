<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentGroupMember extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function group(): BelongsTo
    {
        return $this->belongsTo(TournamentGroup::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(TournamentPlayer::class, 'player_id');
    }
}
