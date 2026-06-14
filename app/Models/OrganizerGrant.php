<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizerGrant extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'source_request_id',
        'status',
        'valid_until',
        'last_renewed_at',
        'free_tournament_creations_remaining',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_until' => 'date',
            'last_renewed_at' => 'datetime',
            'free_tournament_creations_remaining' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceRequest(): BelongsTo
    {
        return $this->belongsTo(TournamentRequest::class, 'source_request_id');
    }
}
