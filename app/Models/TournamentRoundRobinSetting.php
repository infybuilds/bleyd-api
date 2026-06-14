<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentRoundRobinSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'tournament_id',
        'rounds_per_opponent',
        'ranking_mode',
        'points_match_win',
        'points_match_tie',
        'points_game_win',
        'points_game_tie',
        'points_bye',
        'tie_break_1',
        'tie_break_2',
        'tie_break_3',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'points_match_win' => 'decimal:2',
            'points_match_tie' => 'decimal:2',
            'points_game_win' => 'decimal:2',
            'points_game_tie' => 'decimal:2',
            'points_bye' => 'decimal:2',
        ];
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}
