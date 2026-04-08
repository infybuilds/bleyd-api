<?php

use App\Models\Sponsor;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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

test('unauthenticated user cannot access sponsor endpoints', function () {
    $this->getJson('/api/v1/admin/sponsors')->assertUnauthorized();
});

test('player cannot access sponsor endpoints', function () {
    Sanctum::actingAs($this->player);

    $this->getJson('/api/v1/admin/sponsors')->assertForbidden();
    $this->postJson('/api/v1/admin/sponsors')->assertForbidden();
});

test('admin can list sponsors', function () {
    Sponsor::factory()->count(3)->create();

    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/sponsors')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure([
            'data' => [['id', 'name', 'description', 'status', 'created_at']],
            'links',
            'meta',
        ]);
});

test('moderator can list sponsors', function () {
    Sponsor::factory()->count(2)->create();

    Sanctum::actingAs($this->moderator);

    $this->getJson('/api/v1/admin/sponsors')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('admin can create a sponsor', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/sponsors', [
        'name' => 'Takara Tomy',
        'description' => 'Official Beyblade manufacturer.',
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Takara Tomy')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('message', 'Sponsor created.');

    $this->assertDatabaseHas('sponsors', ['name' => 'Takara Tomy']);
});

test('admin can create a sponsor with image', function () {
    Storage::fake('public');
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/sponsors', [
        'name' => 'Sponsor With Logo',
        'description' => 'Has a logo.',
        'picture' => UploadedFile::fake()->image('logo.png', 400, 400),
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Sponsor With Logo');

    $sponsor = Sponsor::query()->latest('id')->firstOrFail();
    $this->assertNotNull($sponsor->picture);
    Storage::disk('public')->assertExists($sponsor->picture);
});

test('admin can view a sponsor', function () {
    $sponsor = Sponsor::factory()->create();

    Sanctum::actingAs($this->admin);

    $this->getJson("/api/v1/admin/sponsors/{$sponsor->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $sponsor->id)
        ->assertJsonPath('data.name', $sponsor->name);
});

test('admin can update a sponsor', function () {
    $sponsor = Sponsor::factory()->create();

    Sanctum::actingAs($this->admin);

    $this->putJson("/api/v1/admin/sponsors/{$sponsor->id}", [
        'name' => 'Updated Sponsor',
        'status' => 'inactive',
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated Sponsor')
        ->assertJsonPath('data.status', 'inactive')
        ->assertJsonPath('message', 'Sponsor updated.');
});

test('admin can delete a sponsor', function () {
    $sponsor = Sponsor::factory()->create();

    Sanctum::actingAs($this->admin);

    $this->deleteJson("/api/v1/admin/sponsors/{$sponsor->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Sponsor deleted.');

    $this->assertDatabaseMissing('sponsors', ['id' => $sponsor->id]);
});

test('store sponsor validates required fields', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/sponsors', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'description']);
});

test('store sponsor validates image type', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/sponsors', [
        'name' => 'Test',
        'description' => 'Test description',
        'picture' => UploadedFile::fake()->create('document.pdf', 100),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['picture']);
});
