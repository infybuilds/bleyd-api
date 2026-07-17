<?php

namespace App\Http\Resources\Api\V1;

use App\Models\TournamentPlayer;
use App\Models\WalletTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class TournamentPlayerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tournament_id' => $this->tournament_id,
            'user_id' => $this->player_profile_id,
            'participant_type' => $this->participant_type ?? TournamentPlayer::PARTICIPANT_REGISTERED,
            'is_guest' => $this->isGuest(),
            'display_name' => $this->displayName(),
            'guest_blader_name' => $this->isGuest() ? $this->guest_blader_name : null,
            'category_id' => $this->category_id,
            'group_id' => $this->group_id,
            'seed' => $this->seed,
            'status' => $this->status,
            'wins' => $this->wins,
            'losses' => $this->losses,
            'draws' => $this->draws,
            'column_num' => $this->column_num,
            'table_order' => $this->table_order,
            'group_number' => $this->group_number,
            'final_rank' => $this->final_rank,
            'eliminated' => $this->eliminated,
            'bracket' => $this->bracket,
            'double_mode' => $this->double_mode,
            'double_win' => $this->double_win,
            'double_lose' => $this->double_lose,
            'score' => $this->score,
            'checked_in_at' => $this->checked_in_at,
            'checked_in_by' => $this->checked_in_by,
            // PRD-28: self-withdrawal request lifecycle.
            'withdrawal_status' => $this->withdrawal_status ?? 'none',
            'withdrawal_requested_at' => $this->withdrawal_requested_at,
            'withdrawal_reason' => $this->withdrawal_reason,
            'withdrawal_reviewed_at' => $this->withdrawal_reviewed_at,
            // PRD-34: derive paid / already-refunded state (from the eager-loaded transactions) so
            // the bladers list can gate the Refund button without extra requests.
            'paid_registration' => $this->resolvePaidRegistration(),
            'is_registration_refunded' => $this->resolveIsRefunded(),
            'payment_proof_path' => $this->payment_proof_path,
            'payment_proof_url' => $this->paymentProofUrl($this->payment_proof_path),
            'user' => $this->whenLoaded('playerProfile', function (): ?array {
                if (! $this->playerProfile) {
                    return null;
                }

                return [
                    'id' => $this->playerProfile->id,
                    'blader_name' => $this->playerProfile->blader_name,
                    'first_name' => $this->playerProfile->first_name,
                    'last_name' => $this->playerProfile->last_name,
                    'gender' => $this->playerProfile->gender,
                ];
            }),
            'category' => $this->whenLoaded('category', function (): ?array {
                if (! $this->category) {
                    return null;
                }

                return [
                    'id' => $this->category->id,
                    'name' => $this->category->name,
                    'status' => $this->category->status,
                ];
            }),
            'checked_in_by_user' => $this->whenLoaded('checkedInByUser', function (): ?array {
                if (! $this->checkedInByUser) {
                    return null;
                }

                return [
                    'id' => $this->checkedInByUser->id,
                    'blader_name' => $this->checkedInByUser->blader_name,
                    'first_name' => $this->checkedInByUser->first_name,
                    'last_name' => $this->checkedInByUser->last_name,
                    'gender' => $this->checkedInByUser->gender,
                    'email' => $this->checkedInByUser->email,
                ];
            }),
            // PRD-18: expose the parent tournament when eager-loaded (admin per-player log).
            'tournament' => $this->whenLoaded('tournament', function (): ?array {
                if (! $this->tournament) {
                    return null;
                }

                return [
                    'id' => $this->tournament->id,
                    'title' => $this->tournament->title,
                    'slug' => $this->tournament->slug,
                    'status' => $this->tournament->status,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * A charged (paid) registration has a TOURNAMENT_REGISTRATION debit. Resolves only from the
     * eager-loaded relation to avoid N+1; null when not loaded.
     */
    private function resolvePaidRegistration(): ?bool
    {
        if ($this->isGuest()) {
            return false;
        }

        if (! $this->relationLoaded('walletTransactions')) {
            return null;
        }

        return $this->walletTransactions->contains(
            fn ($txn): bool => $txn->category === WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION
                && $txn->type === WalletTransaction::TYPE_DEBIT
        );
    }

    private function resolveIsRefunded(): ?bool
    {
        if ($this->isGuest()) {
            return false;
        }

        if (! $this->relationLoaded('walletTransactions')) {
            return null;
        }

        return $this->walletTransactions->contains(
            fn ($txn): bool => $txn->category === WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND
        );
    }

    private function paymentProofUrl(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
