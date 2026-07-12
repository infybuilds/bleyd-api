<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\WalletTransaction;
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
        $tournament = $this->resolveTournament();

        // PRD-29: a child-initiated charge carries the initiating profile (snapshot). Its presence
        // — not the profile's live `kind` — is the durable marker, so attribution stays correct
        // after the child graduates (the row is mutated but blader_name is preserved).
        $childProfile = $this->relationLoaded('playerProfile') ? $this->playerProfile : null;
        $parentName = $this->relationLoaded('actorUser') ? $this->actorUser?->blader_name : null;
        $isChildInitiated = $childProfile !== null;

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
            // PRD-16 + PRD-29: actor resolves to the initiating child when present, else the user.
            'actor_name' => $isChildInitiated ? $childProfile->blader_name : $parentName,
            'actor_kind' => $isChildInitiated ? 'child' : 'user',
            // The parent's shared wallet funds a child-initiated charge (PRD-10); null otherwise.
            'funding_account_name' => $isChildInitiated ? $parentName : null,
            'counterparty_name' => $this->relationLoaded('user') ? $this->user?->blader_name : null,
            'tournament' => $tournament,
            'description' => $this->buildDescription($tournament),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * Resolve the linked tournament from the polymorphic source. Registration rows point at a
     * TournamentPlayer (one hop from the tournament); creation rows point at the Tournament
     * directly. Resolves only from loaded relations to avoid N+1 / lazy queries.
     *
     * @return array{id: int, title: string}|null
     */
    private function resolveTournament(): ?array
    {
        if (! $this->relationLoaded('source')) {
            return null;
        }

        $source = $this->source;

        $tournament = match (true) {
            $source instanceof Tournament => $source,
            $source instanceof TournamentPlayer => $source->relationLoaded('tournament')
                ? $source->tournament
                : null,
            default => null,
        };

        if (! $tournament instanceof Tournament) {
            return null;
        }

        return [
            'id' => (int) $tournament->id,
            'title' => (string) $tournament->title,
        ];
    }

    /**
     * @param  array{id: int, title: string}|null  $tournament
     */
    private function buildDescription(?array $tournament): string
    {
        $title = $tournament['title'] ?? null;

        return match ($this->category) {
            WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION => $title !== null
                ? "Registration fee for {$title}"
                : 'Tournament registration fee',
            // String literal (not a constant) so this display logic does not depend on the
            // refund category constant landing from the PRD-13 branch.
            'tournament_registration_refund' => $title !== null
                ? "Registration refund for {$title}"
                : 'Tournament registration refund',
            WalletTransaction::CATEGORY_TOURNAMENT_CREATION => $title !== null
                ? "Tournament creation: {$title}"
                : 'Tournament creation fee',
            WalletTransaction::CATEGORY_TOP_UP => 'Wallet top-up',
            WalletTransaction::CATEGORY_WITHDRAWAL => 'Wallet withdrawal',
            default => $this->notes ?? (string) $this->category,
        };
    }
}
