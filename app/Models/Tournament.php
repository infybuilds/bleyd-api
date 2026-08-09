<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Tournament extends Model
{
    use HasFactory;

    protected $fillable = [
        'organizer_user_id',
        'category_id',
        'type_id',
        'format_id',
        'winner_player_id',
        'title',
        'summary',
        'description',
        'banner_path',
        'status',
        'visibility',
        'slug',
        'starts_at',
        'ends_at',
        'max_players',
        'has_placement_matches',
        'placement_match_start',
        'auto_assign_stations',
        'region_id',
        'province_id',
        'city_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'has_placement_matches' => 'boolean',
            'auto_assign_stations' => 'boolean',
        ];
    }

    public function organizerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TournamentCategory::class, 'category_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(TournamentType::class, 'type_id');
    }

    public function format(): BelongsTo
    {
        return $this->belongsTo(TournamentFormat::class, 'format_id');
    }

    public function winnerPlayer(): BelongsTo
    {
        return $this->belongsTo(TournamentPlayer::class, 'winner_player_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function province(): BelongsTo
    {
        return $this->belongsTo(Province::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function registration(): HasOne
    {
        return $this->hasOne(TournamentRegistration::class);
    }

    public function players(): HasMany
    {
        return $this->hasMany(TournamentPlayer::class);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(TournamentActivityLog::class);
    }

    public function viewerPlayer(): HasOne
    {
        return $this->hasOne(TournamentPlayer::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(TournamentGroup::class);
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(TournamentRound::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(TournamentMatch::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(TournamentResult::class);
    }

    public function stations(): HasMany
    {
        return $this->hasMany(TournamentStation::class);
    }

    public function swissSettings(): HasOne
    {
        return $this->hasOne(TournamentSwissSetting::class);
    }

    public function roundRobinSettings(): HasOne
    {
        return $this->hasOne(TournamentRoundRobinSetting::class);
    }

    public function doubleElimSettings(): HasOne
    {
        return $this->hasOne(TournamentDoubleElimSetting::class);
    }

    public function doubleStageSettings(): HasOne
    {
        return $this->hasOne(TournamentDoubleStageSetting::class);
    }
}
