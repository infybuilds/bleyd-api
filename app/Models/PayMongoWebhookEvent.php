<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayMongoWebhookEvent extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'paymongo_webhook_events';

    protected $fillable = [
        'event_id',
        'event_type',
        'status',
        'attempts',
        'payload',
        'last_error',
        'processed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
