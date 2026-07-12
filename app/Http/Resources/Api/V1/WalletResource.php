<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Wallet\WalletMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $availableMinor = (int) ($this->available_bz_minor ?? $this->balance_bz_minor);
        $reservedMinor = (int) ($this->reserved_bz_minor ?? 0);

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'balance_bz' => WalletMoney::minorToDecimal((int) $this->balance_bz_minor),
            'available_bz' => WalletMoney::minorToDecimal($availableMinor),
            'reserved_bz' => WalletMoney::minorToDecimal($reservedMinor),
            'minimum_top_up_php' => WalletMoney::minorToDecimal((int) ($this->minimum_top_up_php_minor ?? 0)),
            'minimum_withdrawal_bz' => WalletMoney::minorToDecimal((int) ($this->minimum_withdrawal_bz_minor ?? 0)),
            'withdrawal_fee_rate_percent' => number_format((float) ($this->withdrawal_fee_rate_percent ?? 0), 4, '.', ''),
            'currency' => 'BZ',
            'conversion_rate' => [
                'php' => '1.00',
                'bz' => '1.00',
            ],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
