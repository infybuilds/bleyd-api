<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletWithdrawalRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'user_id',
        'wallet_id',
        'amount_bz_minor',
        'fee_rate_percent',
        'fee_bz_minor',
        'net_bz_minor',
        'bank_name',
        'account_name',
        'account_number',
        'user_notes',
        'admin_notes',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'processing_due_at',
        'processed_at',
        'payout_sender_name',
        'payout_sender_mobile',
        'payout_reference',
        'payout_receipt_path',
        'rejection_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_bz_minor' => 'integer',
            'fee_rate_percent' => 'decimal:4',
            'fee_bz_minor' => 'integer',
            'net_bz_minor' => 'integer',
            'reviewed_at' => 'datetime',
            'processing_due_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function reviewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
