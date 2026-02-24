<?php

namespace App\Events\Incident;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class IncidentReportResponseSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $reportId,
        public readonly int $actorUserId,
        public readonly string $responseType
    )
    {
    }
}
