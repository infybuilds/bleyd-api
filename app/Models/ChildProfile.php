<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ChildProfile extends Model
{
    /** @use HasFactory<\Database\Factories\ChildProfileFactory> */
    use HasFactory;

    public const MAX_PROFILES_PER_PARENT = 3;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'parent_user_id',
        'blader_name',
        'first_name',
        'last_name',
        'gender',
        'birthday',
        'region_id',
        'province_id',
        'city_id',
        'profile_image_path',
        'graduated_to_user_id',
        'graduated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthday' => 'date',
            'graduated_at' => 'datetime',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_user_id');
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

    public function graduatedToUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graduated_to_user_id');
    }

    public function accountUpgrades(): HasMany
    {
        return $this->hasMany(ChildAccountUpgrade::class);
    }

    public function activePendingAccountUpgrade(): HasOne
    {
        return $this->hasOne(ChildAccountUpgrade::class)
            ->where('status', ChildAccountUpgrade::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->latestOfMany();
    }

    public function isGraduated(): bool
    {
        return $this->graduated_at !== null || $this->graduated_to_user_id !== null;
    }

    public function isEligibleForAccountUpgrade(): bool
    {
        return ! $this->isGraduated()
            && $this->birthday !== null
            && $this->birthday->lte(today()->subYears(18));
    }
}
