<?php

namespace Tests\Feature\Api\V1;

use App\Models\IncidentReport;
use App\Models\User;
use App\Notifications\Incident\IncidentReportDecisionNotification;
use App\Notifications\Incident\IncidentReportSubmittedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_notification_endpoints(): void
    {
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->getJson('/api/v1/notifications/unread-count')->assertUnauthorized();
    }

    public function test_user_can_list_notifications_and_mark_them_read(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $reporter = User::factory()->create();

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $user->id,
            'source_type' => 'battle',
            'source_id' => 321,
            'category' => 'duel_dispute',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Notification test incident',
        ]);

        $user->notify(new IncidentReportSubmittedNotification($report));
        $user->notify(new IncidentReportDecisionNotification($report, 'resolved', 5.0));
        $otherUser->notify(new IncidentReportSubmittedNotification($report));

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2);

        $list = $this->getJson('/api/v1/notifications?status=unread');
        $list->assertOk()
            ->assertJsonCount(2, 'data');

        $notificationId = (string) $list->json('data.0.id');

        $this->patchJson("/api/v1/notifications/{$notificationId}/read")
            ->assertOk()
            ->assertJsonPath('data.id', $notificationId)
            ->assertJsonPath('data.is_read', true);

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);

        $this->patchJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.marked_read', 1)
            ->assertJsonPath('data.unread_count', 0);

        $this->getJson('/api/v1/notifications?status=read')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_user_cannot_mark_other_users_notification_as_read(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $reporter = User::factory()->create();

        $report = IncidentReport::query()->create([
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $otherUser->id,
            'source_type' => 'battle',
            'source_id' => 322,
            'category' => 'duel_dispute',
            'status' => 'open',
            'severity' => 'medium',
            'details' => 'Ownership check',
        ]);

        $otherUser->notify(new IncidentReportSubmittedNotification($report));
        $foreignNotificationId = (string) $otherUser->notifications()->firstOrFail()->id;

        Sanctum::actingAs($user);
        $this->patchJson("/api/v1/notifications/{$foreignNotificationId}/read")
            ->assertNotFound();
    }
}
