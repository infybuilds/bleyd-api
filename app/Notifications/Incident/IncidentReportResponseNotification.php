<?php

namespace App\Notifications\Incident;

use App\Models\IncidentReport;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class IncidentReportResponseNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly IncidentReport $report,
        private readonly string $responseType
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
            'event' => 'incident_report_response_submitted',
            'response_type' => $this->responseType,
            'report_id' => (int) $this->report->id,
            'source_type' => (string) $this->report->source_type,
            'source_id' => $this->report->source_id !== null ? (int) $this->report->source_id : null,
            'status' => (string) $this->report->status,
            'severity' => (string) $this->report->severity,
        ];
    }
}
