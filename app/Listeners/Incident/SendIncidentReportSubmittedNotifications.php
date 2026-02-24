<?php

namespace App\Listeners\Incident;

use App\Events\Incident\IncidentReportSubmitted;
use App\Listeners\Incident\Concerns\InteractsWithIncidentNotificationRecipients;
use App\Notifications\Incident\IncidentReportSubmittedNotification;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Bus\Queueable;

class SendIncidentReportSubmittedNotifications implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;
    use Queueable;
    use InteractsWithIncidentNotificationRecipients;

    public function __construct()
    {
        $this->onQueue((string) config('queue.notifications_queue', 'notifications'));
    }

    public function handle(IncidentReportSubmitted $event): void
    {
        $report = $this->incidentReport($event->reportId);
        if (! $report) {
            return;
        }

        $notification = new IncidentReportSubmittedNotification($report);
        $this->notifyUsersByIds(
            userIds: [(int) ($report->reported_user_id ?? 0)],
            notification: $notification,
            exceptUserIds: [$event->actorUserId]
        );

        $this->notifyStaff(
            notification: $notification,
            exceptUserIds: [$event->actorUserId]
        );
    }
}
