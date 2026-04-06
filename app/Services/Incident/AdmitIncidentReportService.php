<?php

namespace App\Services\Incident;

use App\Models\IncidentReport;
use App\Models\IncidentReportComment;
use App\Models\User;
use App\Services\Battle\BattleFinalizationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdmitIncidentReportService
{
    public function __construct(
        private readonly BattleFinalizationService $battleFinalizationService,
        private readonly IncidentReportResolutionService $resolutionService
    ) {
    }

    public function admit(IncidentReport $report, User $user, string $message = ''): IncidentReport
    {
        $admitMessage = trim($message);

        return DB::transaction(function () use ($report, $user, $admitMessage): IncidentReport {
            /** @var IncidentReport $lockedReport */
            $lockedReport = IncidentReport::query()
                ->whereKey($report->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($lockedReport->status, ['open', 'under_review'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Only open or under-review reports can be admitted.'],
                ]);
            }

            IncidentReportComment::query()->create([
                'report_id' => (int) $lockedReport->id,
                'author_user_id' => (int) $user->id,
                'comment' => $admitMessage !== ''
                    ? $admitMessage
                    : 'I admit this report and accept moderator review.',
                'is_internal' => false,
            ]);

            if ($this->shouldFinalizeBattleFromAdmission($lockedReport)) {
                $battle = $lockedReport->battle()->first();
                if (! $battle) {
                    throw ValidationException::withMessages([
                        'report' => ['Unable to resolve the reported duel for this incident.'],
                    ]);
                }

                $this->battleFinalizationService->finalizeReportedAdmission(
                    $battle,
                    (int) $lockedReport->reporter_user_id,
                    (int) $lockedReport->reported_user_id
                );
            }

            return $this->resolutionService->resolve(
                $lockedReport,
                $user,
                'closed',
                'Player conceded: ' . ($admitMessage !== '' ? $admitMessage : 'I admit this report and accept moderator review.'),
                null
            );
        });
    }

    private function shouldFinalizeBattleFromAdmission(IncidentReport $report): bool
    {
        return $report->source_type === 'battle'
            && (string) $report->category === 'duel_dispute'
            && (int) ($report->source_id ?? 0) > 0
            && (int) ($report->reporter_user_id ?? 0) > 0
            && (int) ($report->reported_user_id ?? 0) > 0;
    }
}
