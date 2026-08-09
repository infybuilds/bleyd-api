<?php

namespace App\Observers;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\TournamentRound;
use App\Models\TournamentStation;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Tournament\TournamentActivityLogger;
use Illuminate\Database\Eloquent\Model;

class TournamentActivityObserver
{
    public function __construct(private readonly TournamentActivityLogger $logger) {}

    public function created(Model $model): void
    {
        if ($model instanceof Tournament) {
            $this->recordTournamentCreated($model);
        } elseif ($model instanceof TournamentRegistration) {
            $this->recordRegistrationSettingsCreated($model);
        } elseif ($model instanceof TournamentPlayer) {
            $this->recordPlayerCreated($model);
        } elseif ($model instanceof TournamentRound) {
            $this->recordRoundCreated($model);
        } elseif ($model instanceof TournamentStation) {
            $this->recordStationCreated($model);
        } elseif ($model instanceof WalletTransaction) {
            $this->recordRegistrationFee($model);
        }
    }

    public function updated(Model $model): void
    {
        if ($model instanceof Tournament) {
            $this->recordTournamentUpdated($model);
        } elseif ($model instanceof TournamentRegistration) {
            $this->recordRegistrationSettingsUpdated($model);
        } elseif ($model instanceof TournamentPlayer) {
            $this->recordPlayerUpdated($model);
        } elseif ($model instanceof TournamentMatch) {
            $this->recordMatchUpdated($model);
        } elseif ($model instanceof TournamentStation) {
            $this->recordStationUpdated($model);
        }
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof TournamentPlayer) {
            $this->recordPlayerRemoved($model);
        } elseif ($model instanceof TournamentStation) {
            $this->recordStationDeleted($model);
        }
    }

    private function recordTournamentCreated(Tournament $tournament): void
    {
        $this->logger->record(
            $tournament,
            'tournament',
            'tournament.created',
            'The tournament was created.',
            ['title' => $tournament->title],
        );
    }

    private function recordTournamentUpdated(Tournament $tournament): void
    {
        if ($tournament->wasChanged('status')) {
            $status = (string) $tournament->status;
            $descriptions = [
                'registration_open' => 'Registration was opened.',
                'registration_closed' => 'Registration was closed.',
                'ongoing' => 'The tournament started and its bracket was generated.',
                'completed' => 'The tournament was completed.',
                'cancelled' => 'The tournament was cancelled.',
            ];

            $this->logger->record(
                $tournament,
                $status === 'ongoing' ? 'bracket' : 'tournament',
                "tournament.status.{$status}",
                $descriptions[$status] ?? 'The tournament status was updated.',
                ['from' => $tournament->getOriginal('status'), 'to' => $status],
            );

            return;
        }

        $visibleChanges = array_values(array_diff(
            array_keys($tournament->getChanges()),
            ['updated_at', 'winner_player_id'],
        ));

        if ($visibleChanges !== []) {
            $this->logger->record(
                $tournament,
                'tournament',
                'tournament.updated',
                'Tournament details were updated.',
                ['fields' => $visibleChanges],
            );
        }
    }

    private function recordRegistrationSettingsCreated(TournamentRegistration $registration): void
    {
        $this->logger->record(
            $registration->tournament,
            'registration',
            'registration.settings_created',
            'Registration settings were configured.',
            $this->registrationMetadata($registration),
        );
    }

    private function recordRegistrationSettingsUpdated(TournamentRegistration $registration): void
    {
        $changes = array_values(array_diff(array_keys($registration->getChanges()), ['updated_at']));
        if ($changes === []) {
            return;
        }

        $this->logger->record(
            $registration->tournament,
            'registration',
            'registration.settings_updated',
            'Registration settings were updated.',
            ['fields' => $changes, ...$this->registrationMetadata($registration)],
        );
    }

    private function recordPlayerCreated(TournamentPlayer $player): void
    {
        $player->loadMissing('playerProfile');
        $name = $player->displayName();
        $isGuest = $player->isGuest();

        $this->logger->record(
            $player->tournament,
            'registration',
            $isGuest ? 'registration.guest_added' : 'registration.joined',
            match (true) {
                $isGuest => "{$name} was added as a guest blader.",
                $player->status === 'pending' => "{$name} requested to join the tournament.",
                default => "{$name} joined the tournament.",
            },
            $this->playerMetadata($player),
        );
    }

    private function recordPlayerUpdated(TournamentPlayer $player): void
    {
        $player->loadMissing('playerProfile');
        $name = $player->displayName();

        if ($player->wasChanged('checked_in_at') && $player->checked_in_at !== null) {
            $this->logger->record(
                $player->tournament,
                'registration',
                'registration.checked_in',
                "{$name} checked in.",
                $this->playerMetadata($player),
            );
        }

        if ($player->wasChanged('status')) {
            $status = (string) $player->status;
            $description = match ($status) {
                'active' => "{$name}'s registration was approved.",
                'declined' => "{$name}'s registration was declined.",
                default => "{$name}'s registration status changed to {$status}.",
            };

            $this->logger->record(
                $player->tournament,
                'registration',
                "registration.status.{$status}",
                $description,
                [
                    ...$this->playerMetadata($player),
                    'from' => $player->getOriginal('status'),
                    'to' => $status,
                ],
            );
        }

        if ($player->wasChanged('withdrawal_status')) {
            $status = (string) $player->withdrawal_status;
            $description = match ($status) {
                TournamentPlayer::WITHDRAWAL_REQUESTED => "{$name} requested to withdraw.",
                TournamentPlayer::WITHDRAWAL_DECLINED => "{$name}'s withdrawal request was declined.",
                TournamentPlayer::WITHDRAWAL_NONE => "{$name} cancelled their withdrawal request.",
                default => "{$name}'s withdrawal status changed to {$status}.",
            };

            $this->logger->record(
                $player->tournament,
                'registration',
                "registration.withdrawal.{$status}",
                $description,
                $this->playerMetadata($player),
            );
        }

        if ($player->wasChanged('seed')) {
            $this->logger->record(
                $player->tournament,
                'bracket',
                'bracket.seed_updated',
                "{$name}'s seed was changed from {$player->getOriginal('seed')} to {$player->seed}.",
                $this->playerMetadata($player),
            );
        }
    }

    private function recordPlayerRemoved(TournamentPlayer $player): void
    {
        $player->loadMissing('playerProfile');
        $name = $player->displayName();

        $this->logger->record(
            $player->tournament,
            'registration',
            'registration.removed',
            "{$name} was removed from the tournament.",
            $this->playerMetadata($player),
        );
    }

    private function recordRoundCreated(TournamentRound $round): void
    {
        $label = $round->round_number ? "Round {$round->round_number}" : 'A bracket round';

        $this->logger->record(
            $round->tournament,
            'bracket',
            'bracket.round_generated',
            "{$label} was generated.",
            [
                'round_id' => $round->id,
                'round_number' => $round->round_number,
                'bracket' => $round->bracket,
                'group_number' => $round->group_number,
            ],
        );
    }

    private function recordMatchUpdated(TournamentMatch $match): void
    {
        $match->loadMissing(['participant1.playerProfile', 'participant2.playerProfile', 'winnerPlayer.playerProfile', 'station']);

        if ($match->wasChanged('station_id')) {
            $stationName = $match->station?->name ?? 'Unassigned';
            $this->logger->record(
                $match->tournament,
                'station',
                'match.station_updated',
                "Match #{$match->match_number} was moved to {$stationName}.",
                $this->matchMetadata($match),
            );
        }

        if ($match->wasChanged('status') && $match->status === 'ongoing') {
            $this->logger->record(
                $match->tournament,
                'match',
                'match.started',
                "Match #{$match->match_number} started.",
                $this->matchMetadata($match),
            );
        }

        if ($match->wasChanged('status') && $match->status === 'completed') {
            $playerOne = $match->participant1?->displayName() ?? 'TBD';
            $playerTwo = $match->participant2?->displayName() ?? 'TBD';
            $winner = $match->winnerPlayer?->displayName();
            $score = "{$match->participant1_score}-{$match->participant2_score}";
            $description = $winner
                ? "{$winner} won Match #{$match->match_number}: {$playerOne} vs {$playerTwo}, {$score}."
                : "Match #{$match->match_number} finished: {$playerOne} vs {$playerTwo}, {$score}.";

            $this->logger->record(
                $match->tournament,
                'match',
                'match.result_reported',
                $description,
                $this->matchMetadata($match),
            );
        }
    }

    private function recordStationCreated(TournamentStation $station): void
    {
        $this->logger->record(
            $station->tournament,
            'station',
            'station.created',
            "Station {$station->name} was added.",
            ['station_id' => $station->id, 'station_name' => $station->name],
        );
    }

    private function recordStationUpdated(TournamentStation $station): void
    {
        $changes = array_values(array_diff(array_keys($station->getChanges()), ['updated_at']));
        if ($changes === []) {
            return;
        }

        $this->logger->record(
            $station->tournament,
            'station',
            'station.updated',
            "Station {$station->name} was updated.",
            ['station_id' => $station->id, 'station_name' => $station->name, 'fields' => $changes],
        );
    }

    private function recordStationDeleted(TournamentStation $station): void
    {
        $this->logger->record(
            $station->tournament,
            'station',
            'station.deleted',
            "Station {$station->name} was removed.",
            ['station_id' => $station->id, 'station_name' => $station->name],
        );
    }

    private function recordRegistrationFee(WalletTransaction $transaction): void
    {
        if (! in_array($transaction->category, [
            WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION,
            WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND,
        ], true) || $transaction->source_type !== TournamentPlayer::class) {
            return;
        }

        $isRefund = $transaction->category === WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND;
        $isCanonicalLedgerLeg = $isRefund
            ? $transaction->type === WalletTransaction::TYPE_CREDIT
            : $transaction->type === WalletTransaction::TYPE_DEBIT;
        if (! $isCanonicalLedgerLeg) {
            return;
        }

        $player = TournamentPlayer::query()->with('playerProfile')->find($transaction->source_id);
        if (! $player) {
            return;
        }

        $amount = number_format($transaction->amount_bz_minor / 100, 2);
        $name = $player->displayName();
        $actor = $transaction->actor_user_id ? User::query()->find($transaction->actor_user_id) : null;

        $this->logger->record(
            $player->tournament,
            'fee',
            $isRefund ? 'fee.refunded' : 'fee.paid',
            $isRefund
                ? "{$amount} BZ was refunded for {$name}."
                : "{$name} paid a {$amount} BZ registration fee.",
            [
                ...$this->playerMetadata($player),
                'amount_bz_minor' => $transaction->amount_bz_minor,
                'wallet_transaction_id' => $transaction->id,
            ],
            $actor,
        );
    }

    /** @return array<string, mixed> */
    private function registrationMetadata(TournamentRegistration $registration): array
    {
        return [
            'registration_type' => $registration->registration_type,
            'fee_type' => $registration->fee_type,
            'fee_amount' => $registration->fee_amount,
            'require_payment' => $registration->require_payment,
            'require_approval' => $registration->require_approval,
            'require_check_in' => $registration->require_check_in,
        ];
    }

    /** @return array<string, mixed> */
    private function playerMetadata(TournamentPlayer $player): array
    {
        return [
            'player_id' => $player->id,
            'player_name' => $player->displayName(),
            'participant_type' => $player->participant_type,
        ];
    }

    /** @return array<string, mixed> */
    private function matchMetadata(TournamentMatch $match): array
    {
        return [
            'match_id' => $match->id,
            'match_number' => $match->match_number,
            'round_id' => $match->round_id,
            'station_id' => $match->station_id,
            'participant1_id' => $match->participant1_id,
            'participant2_id' => $match->participant2_id,
            'winner_player_id' => $match->winner_player_id,
            'participant1_score' => $match->participant1_score,
            'participant2_score' => $match->participant2_score,
            'result' => $match->result,
        ];
    }
}
