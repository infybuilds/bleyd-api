<?php

namespace App\Listeners\Incident;

use App\Events\Incident\IncidentReportResponseSubmitted;
use App\Listeners\Incident\Concerns\InteractsWithIncidentNotificationRecipients;
use App\Notifications\Incident\IncidentReportResponseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;

class SendIncidentReportResponseNotifications implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;
    use Queueable;
    use InteractsWithIncidentNotificationRecipients;

    public function __construct()
    {
        $this->onQueue((string) config('queue.notifications_queue', 'notifications'));
    }

    public function handle(IncidentReportResponseSubmitted $event): void
    {
        $report = $this->incidentReport($event->reportId);
        if (! $report) {
            return;
        }

        $notification = new IncidentReportResponseNotification($report, $event->responseType);

        $this->notifyUsersByIds(
            userIds: [
                (int) ($report->reporter_user_id ?? 0),
                (int) ($report->reported_user_id ?? 0),
            ],
            notification: $notification,
            exceptUserIds: [$event->actorUserId]
        );

        $this->notifyStaff(
            notification: $notification,
            exceptUserIds: [$event->actorUserId]
        );
    }
}
