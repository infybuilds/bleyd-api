<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Wallet\WalletMoney;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletTopUpResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'wallet_id' => $this->wallet_id,
            'amount_php' => WalletMoney::minorToDecimal((int) $this->amount_php_minor),
            'amount_bz' => WalletMoney::minorToDecimal((int) $this->amount_bz_minor),
            'status' => $this->status,
            'reference' => $this->reference,
            'provider' => $this->provider,
            'provider_checkout_id' => $this->provider_checkout_id,
            'provider_payment_id' => $this->provider_payment_id,
            'checkout_url' => $this->checkout_url ?? null,
            'paid_at' => $this->paid_at,
            'user' => $this->whenLoaded('user', function (): ?array {
                if (! $this->user) {
                    return null;
                }

                return [
                    'id' => $this->user->id,
                    'blader_name' => $this->user->blader_name,
                    'email' => $this->user->email,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
