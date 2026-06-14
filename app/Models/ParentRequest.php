<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ParentRequest extends Model
{
    use HasFactory;

    public const TYPE_PARENT_ACCESS = 'parent_access';

    public const TYPE_ADDITIONAL_CHILD_SLOT = 'additional_child_slot';

    public const STATUS_FOR_VERIFICATION = 'for_verification';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'requester_user_id',
        'request_type',
        'requested_additional_slots',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'id_front_image',
        'id_back_image',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'requested_additional_slots' => 'integer',
        ];
    }

    public function scopeForType(Builder $query, string $requestType): Builder
    {
        return $query->where('request_type', $requestType);
    }

    public function isParentAccess(): bool
    {
        return $this->request_type === self::TYPE_PARENT_ACCESS;
    }

    public function isAdditionalChildSlot(): bool
    {
        return $this->request_type === self::TYPE_ADDITIONAL_CHILD_SLOT;
    }

    public function requesterUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function reviewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
