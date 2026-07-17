<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TournamentRegistration extends Model
{
    use HasFactory;

    protected $fillable = [
        'tournament_id',
        'registration_type',
        'fee_type',
        'fee_amount',
        'require_payment',
        'require_approval',
        'require_check_in',
        'check_in_duration',
        'check_in_admin_only',
        'check_in_closed_at',
        'is_tentative',
        'timezone',
        'registration_start_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fee_amount' => 'decimal:2',
            'require_payment' => 'boolean',
            'require_approval' => 'boolean',
            'require_check_in' => 'boolean',
            'check_in_admin_only' => 'boolean',
            'is_tentative' => 'boolean',
            'check_in_closed_at' => 'datetime',
            'registration_start_at' => 'datetime',
        ];
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}
