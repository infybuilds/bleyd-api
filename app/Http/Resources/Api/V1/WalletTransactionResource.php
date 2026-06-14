<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Wallet\WalletMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'wallet_id' => $this->wallet_id,
            'user_id' => $this->user_id,
            'actor_user_id' => $this->actor_user_id,
            'type' => $this->type,
            'category' => $this->category,
            'amount_bz' => WalletMoney::minorToDecimal((int) $this->amount_bz_minor),
            'balance_before_bz' => WalletMoney::minorToDecimal((int) $this->balance_before_bz_minor),
            'balance_after_bz' => WalletMoney::minorToDecimal((int) $this->balance_after_bz_minor),
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
