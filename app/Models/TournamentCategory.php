<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TournamentCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'status',
    ];

    public function tournaments(): HasMany
    {
        return $this->hasMany(Tournament::class, 'category_id');
    }

    public function players(): HasMany
    {
        return $this->hasMany(TournamentPlayer::class, 'category_id');
    }
}
