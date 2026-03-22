<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthday' => 'date',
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
}
