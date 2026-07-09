<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizerGrant extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_REVOKED = 'revoked';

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

    public function isActiveNow(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->valid_until !== null
            && $this->valid_until->gte(now()->startOfDay());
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
