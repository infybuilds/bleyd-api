<?php

use App\Models\Announcement;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RbacSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    $this->player = User::factory()->create();
    $this->player->assignRole('player');
});

test('unauthenticated user cannot access announcement endpoints', function () {
    $this->getJson('/api/v1/admin/announcements')->assertUnauthorized();
});

test('player cannot access announcement endpoints', function () {
    Sanctum::actingAs($this->player);

    $this->getJson('/api/v1/admin/announcements')->assertForbidden();
    $this->postJson('/api/v1/admin/announcements')->assertForbidden();
});

test('admin can list announcements', function () {
    Announcement::factory()->count(3)->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/announcements')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure([
            'data' => [['id', 'title', 'content', 'status', 'author_user_id', 'created_at']],
            'links',
            'meta',
        ]);
});

test('moderator can list announcements', function () {
    Announcement::factory()->count(2)->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->moderator);

    $this->getJson('/api/v1/admin/announcements')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('admin can create an announcement', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/announcements', [
        'title' => 'Server Maintenance',
        'content' => "Scheduled maintenance on Saturday 10pm-12am.\n\nRankings will be paused during the window.",
        'expires_at' => now()->addDays(3)->toDateTimeString(),
    ])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Server Maintenance')
        ->assertJsonPath('data.content', '<p>Scheduled maintenance on Saturday 10pm-12am.</p><p>Rankings will be paused during the window.</p>')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.author_user_id', $this->admin->id)
        ->assertJsonPath('message', 'Announcement created.');

    $this->assertDatabaseHas('announcements', [
        'title' => 'Server Maintenance',
        'author_user_id' => $this->admin->id,
    ]);
});

test('admin can view an announcement', function () {
    $announcement = Announcement::factory()->create([
        'author_user_id' => $this->admin->id,
        'content' => '<script>alert(1)</script><h3>Read This</h3><p>Server <span style="background-color: yellow">notice</span> <a href="https://example.com" target="_blank">details</a></p>',
    ]);

    Sanctum::actingAs($this->admin);

    $response = $this->getJson("/api/v1/admin/announcements/{$announcement->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $announcement->id)
        ->assertJsonPath('data.author.id', $this->admin->id);

    $content = (string) $response->json('data.content');

    expect($content)
        ->toContain('<h3>Read This</h3>')
        ->toContain('<mark>notice</mark>')
        ->toContain('rel="noopener noreferrer nofollow"')
        ->not->toContain('<script')
        ->not->toContain('javascript:');
});

test('admin can update an announcement', function () {
    $announcement = Announcement::factory()->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->admin);

    $this->putJson("/api/v1/admin/announcements/{$announcement->id}", [
        'title' => 'Updated Announcement',
        'status' => 'inactive',
    ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Updated Announcement')
        ->assertJsonPath('data.status', 'inactive')
        ->assertJsonPath('message', 'Announcement updated.');
});

test('admin can delete an announcement', function () {
    $announcement = Announcement::factory()->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->admin);

    $this->deleteJson("/api/v1/admin/announcements/{$announcement->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Announcement deleted.');

    $this->assertDatabaseMissing('announcements', ['id' => $announcement->id]);
});

test('store announcement validates required fields', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/announcements', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['title', 'content']);
});
