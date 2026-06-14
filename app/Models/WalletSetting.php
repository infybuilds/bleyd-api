<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletSetting extends Model
{
    public const WITHDRAWAL_FEE_RATE_PERCENT = 'withdrawal_fee_rate_percent';

    protected $fillable = [
        'key',
        'value',
    ];
}
