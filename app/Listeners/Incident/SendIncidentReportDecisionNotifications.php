<?php

namespace App\Listeners\Incident;

use App\Events\Incident\IncidentReportDecisionPosted;
use App\Listeners\Incident\Concerns\InteractsWithIncidentNotificationRecipients;
use App\Notifications\Incident\IncidentReportDecisionNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;

class SendIncidentReportDecisionNotifications implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;
    use Queueable;
    use InteractsWithIncidentNotificationRecipients;

    public function __construct()
    {
        $this->onQueue((string) config('queue.notifications_queue', 'notifications'));
    }

    public function handle(IncidentReportDecisionPosted $event): void
    {
        $report = $this->incidentReport($event->reportId);
        if (! $report) {
            return;
        }

        $notification = new IncidentReportDecisionNotification(
            report: $report,
            decision: $event->decision,
            penaltyPoints: $event->penaltyPoints
        );

        $this->notifyUsersByIds(
            userIds: [
                (int) ($report->reporter_user_id ?? 0),
                (int) ($report->reported_user_id ?? 0),
            ],
            notification: $notification,
            exceptUserIds: [$event->resolverUserId]
        );
    }
}
