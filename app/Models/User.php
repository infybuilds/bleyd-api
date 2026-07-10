<?php

namespace App\Models;

use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements MustVerifyEmailContract
{
    use HasApiTokens, HasFactory, HasRoles, MustVerifyEmail, Notifiable;

    protected string $guard_name = 'sanctum';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'gender',
        'birthday',
        'blader_name',
        'profile_image_path',
        'email',
        'password',
        'suspended_at',
        'suspension_reason',
        'suspension_ends_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'suspended_at' => 'datetime',
            'suspension_ends_at' => 'datetime',
            'birthday' => 'date',
            'password' => 'hashed',
        ];
    }

    public function isSuspended(): bool
    {
        if ($this->suspended_at === null) {
            return false;
        }

        if ($this->suspension_ends_at === null) {
            return true;
        }

        return $this->suspension_ends_at->isFuture();
    }

    public function address(): HasOne
    {
        return $this->hasOne(UserAddress::class, 'user_id');
    }

    public function tournamentRequests(): HasMany
    {
        return $this->hasMany(TournamentRequest::class, 'requester_user_id');
    }

    public function parentRequests(): HasMany
    {
        return $this->hasMany(ParentRequest::class, 'requester_user_id');
    }

    /**
     * PRD-03: the retained, approved parent-access request that holds this parent's verified ID
     * images — the durable source for admin re-review after the request lifecycle has ended.
     */
    public function approvedParentAccessRequest(): HasOne
    {
        return $this->hasOne(ParentRequest::class, 'requester_user_id')
            ->where('request_type', ParentRequest::TYPE_PARENT_ACCESS)
            ->where('status', ParentRequest::STATUS_APPROVED)
            ->latestOfMany();
    }

    public function organizedTournaments(): HasMany
    {
        return $this->hasMany(Tournament::class, 'organizer_user_id');
    }

    public function organizerGrant(): HasOne
    {
        return $this->hasOne(OrganizerGrant::class);
    }

    public function tournamentPlayers(): HasMany
    {
        return $this->hasMany(TournamentPlayer::class);
    }

    public function tournamentCheckIns(): HasMany
    {
        return $this->hasMany(TournamentPlayer::class, 'checked_in_by');
    }

    public function battlesAsUser(): HasMany
    {
        return $this->hasMany(Battle::class, 'user_id');
    }

    public function battlesAsChallenger(): HasMany
    {
        return $this->hasMany(Battle::class, 'challenger_id');
    }

    public function wonBattles(): HasMany
    {
        return $this->hasMany(Battle::class, 'winner_user_id');
    }

    public function lostBattles(): HasMany
    {
        return $this->hasMany(Battle::class, 'loser_user_id');
    }

    public function reportedIncidents(): HasMany
    {
        return $this->hasMany(IncidentReport::class, 'reporter_user_id');
    }

    public function incidentsAgainst(): HasMany
    {
        return $this->hasMany(IncidentReport::class, 'reported_user_id');
    }

    public function resolvedIncidents(): HasMany
    {
        return $this->hasMany(IncidentReport::class, 'resolved_by_user_id');
    }

    public function incidentComments(): HasMany
    {
        return $this->hasMany(IncidentReportComment::class, 'author_user_id');
    }

    public function rankingScores(): HasMany
    {
        return $this->hasMany(RankingScore::class);
    }

    public function rankingHistoryEntries(): HasMany
    {
        return $this->hasMany(RankingHistory::class);
    }

    public function childProfiles(): HasMany
    {
        return $this->hasMany(ChildProfile::class, 'parent_user_id');
    }

    public function childAccountUpgrades(): HasMany
    {
        return $this->hasMany(ChildAccountUpgrade::class, 'parent_user_id');
    }

    public function playerProfiles(): HasMany
    {
        return $this->hasMany(PlayerProfile::class, 'owner_user_id');
    }

    public function accountPlayerProfile(): HasOne
    {
        return $this->hasOne(PlayerProfile::class, 'user_id');
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function walletTopUps(): HasMany
    {
        return $this->hasMany(WalletTopUp::class);
    }

    public function walletWithdrawalRequests(): HasMany
    {
        return $this->hasMany(WalletWithdrawalRequest::class);
    }
}
