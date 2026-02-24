<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TournamentGroup extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(TournamentGroupMember::class, 'group_id');
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(TournamentPlayer::class, 'tournament_group_members', 'group_id', 'player_id');
    }
}
