<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TournamentFormat extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
    ];

    public function tournaments(): HasMany
    {
        return $this->hasMany(Tournament::class, 'format_id');
    }

    public function doubleStageSettings(): HasMany
    {
        return $this->hasMany(TournamentDoubleStageSetting::class, 'group_stage_format_id');
    }
}
