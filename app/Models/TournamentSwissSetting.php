<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentSwissSetting extends Model
{
    use HasFactory;

    protected $guarded = [];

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
