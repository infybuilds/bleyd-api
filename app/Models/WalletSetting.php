<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletSetting extends Model
{
    public const WITHDRAWAL_FEE_RATE_PERCENT = 'withdrawal_fee_rate_percent';
    public const MINIMUM_TOP_UP_PHP = 'minimum_top_up_php';

    protected $fillable = [
        'key',
        'value',
    ];
}
