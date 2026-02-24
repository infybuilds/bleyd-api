<?php

namespace App\Listeners\Incident\Concerns;

use App\Models\IncidentReport;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

trait InteractsWithIncidentNotificationRecipients
{
    protected function incidentReport(int $reportId): ?IncidentReport
    {
        return IncidentReport::query()
            ->whereKey($reportId)
            ->first();
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array<int, int>  $exceptUserIds
     */
    protected function notifyUsersByIds(
        array $userIds,
        Notification $notification,
        array $exceptUserIds = []
    ): void {
        $filteredIds = array_values(array_unique(array_filter(
            $userIds,
            fn (int $userId): bool => $userId > 0 && ! in_array($userId, $exceptUserIds, true)
        )));

        if ($filteredIds === []) {
            return;
        }

        $users = User::query()
            ->whereIn('id', $filteredIds)
            ->get();

        if ($users->isEmpty()) {
            return;
        }

        NotificationFacade::send($users, $notification);
    }

    /**
     * @param  array<int, int>  $exceptUserIds
     */
    protected function notifyStaff(Notification $notification, array $exceptUserIds = []): void
    {
        $staffQuery = User::query()->whereHas('roles', function ($query): void {
            $query->whereIn('name', ['admin', 'moderator'])
                ->where('guard_name', 'sanctum');
        });

        if ($exceptUserIds !== []) {
            $staffQuery->whereNotIn('id', array_unique($exceptUserIds));
        }

        $staff = $staffQuery->get();
        if ($staff->isEmpty()) {
            return;
        }

        NotificationFacade::send($staff, $notification);
    }
}
