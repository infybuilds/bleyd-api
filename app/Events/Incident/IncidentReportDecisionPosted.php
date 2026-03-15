<?php

namespace App\Events\Incident;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class IncidentReportDecisionPosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $reportId,
        public readonly int $resolverUserId,
        public readonly string $decision,
        public readonly ?float $penaltyPoints = null,
        public readonly ?float $reporterPenaltyPoints = null
    )
    {
    }
}
