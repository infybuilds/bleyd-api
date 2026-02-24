<?php

namespace App\Notifications\Incident;

use App\Models\IncidentReport;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class IncidentReportDecisionNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly IncidentReport $report,
        private readonly string $decision,
        private readonly ?float $penaltyPoints = null
    )
    {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'incident_report_decision_posted',
            'decision' => $this->decision,
            'penalty_points' => $this->penaltyPoints,
            'report_id' => (int) $this->report->id,
            'source_type' => (string) $this->report->source_type,
            'source_id' => $this->report->source_id !== null ? (int) $this->report->source_id : null,
            'status' => (string) $this->report->status,
            'severity' => (string) $this->report->severity,
            'resolved_by_user_id' => $this->report->resolved_by_user_id !== null
                ? (int) $this->report->resolved_by_user_id
                : null,
            'resolved_at' => $this->report->resolved_at?->toISOString(),
        ];
    }
}
