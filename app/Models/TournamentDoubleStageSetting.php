<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentDoubleStageSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'tournament_id',
        'group_size',
        'advance_per_group',
        'group_stage_format_id',
    ];

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function groupStageFormat(): BelongsTo
    {
        return $this->belongsTo(TournamentFormat::class, 'group_stage_format_id');
    }
}
