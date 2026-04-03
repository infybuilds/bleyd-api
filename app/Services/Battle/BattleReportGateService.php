<?php

namespace App\Services\Battle;

use App\Models\User;

class BattleReportGateService
{
    /**
     * Duel reports hold the reported duel itself. They do not globally block
     * the reported player from starting unrelated duels.
     *
     * @return array{has_open_report: bool, open_report_id: int|null}
     */
    public function forUser(User $user): array
    {
        return [
            'has_open_report' => false,
            'open_report_id' => null,
        ];
    }
}
