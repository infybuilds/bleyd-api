<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentSwissSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'tournament_id',
        'points_match_win',
        'points_match_tie',
        'points_game_win',
        'points_game_tie',
        'points_bye',
        'total_rounds',
        'initial_total_rounds',
        'ranking_mode',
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
            'total_rounds' => 'integer',
            'initial_total_rounds' => 'integer',
        ];
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}
