<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WalletSetting extends Model
{
    public const WITHDRAWAL_FEE_RATE_PERCENT = 'withdrawal_fee_rate_percent';

    public const MINIMUM_TOP_UP_PHP = 'minimum_top_up_php';

    public const TOURNAMENT_CREATION_FEE_BZ = 'tournament_creation_fee_bz';

    public const MINIMUM_WITHDRAWAL_BZ = 'minimum_withdrawal_bz';

    protected $fillable = [
        'key',
        'value',
    ];
}
