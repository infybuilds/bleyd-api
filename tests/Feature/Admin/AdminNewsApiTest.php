<?php

use App\Models\NewsArticle;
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

test('unauthenticated user cannot access news endpoints', function () {
    $this->getJson('/api/v1/admin/news')->assertUnauthorized();
});

test('player cannot access news endpoints', function () {
    Sanctum::actingAs($this->player);

    $this->getJson('/api/v1/admin/news')->assertForbidden();
    $this->postJson('/api/v1/admin/news')->assertForbidden();
});

test('admin can list news articles', function () {
    NewsArticle::factory()->count(3)->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/admin/news')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure([
            'data' => [['id', 'title', 'summary', 'status', 'author_user_id', 'created_at']],
            'links',
            'meta',
        ]);
});

test('moderator can list news articles', function () {
    NewsArticle::factory()->count(2)->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->moderator);

    $this->getJson('/api/v1/admin/news')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('admin can create a news article', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/news', [
        'title' => 'Tournament Season Starts',
        'summary' => 'The new tournament season begins this week.',
        'description' => "Full details about the upcoming season.\n\nBring your launchers.",
        'expires_at' => now()->addDays(7)->toDateTimeString(),
    ])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Tournament Season Starts')
        ->assertJsonPath('data.description', '<p>Full details about the upcoming season.</p><p>Bring your launchers.</p>')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.author_user_id', $this->admin->id)
        ->assertJsonPath('message', 'News article created.');

    $this->assertDatabaseHas('news_articles', [
        'title' => 'Tournament Season Starts',
        'author_user_id' => $this->admin->id,
    ]);
});

test('admin can create a news article with image', function () {
    Storage::fake('public');
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/news', [
        'title' => 'With Image',
        'summary' => 'Test summary',
        'picture' => UploadedFile::fake()->image('banner.jpg', 913, 540),
    ])
        ->assertCreated()
        ->assertJsonPath('data.title', 'With Image');

    $article = NewsArticle::query()->latest('id')->firstOrFail();
    $this->assertNotNull($article->picture);
    Storage::disk('public')->assertExists($article->picture);
});

test('admin can view a news article', function () {
    $article = NewsArticle::factory()->create([
        'author_user_id' => $this->admin->id,
        'description' => '<script>alert(1)</script><h2>Visible Heading</h2><p>Body <a href="javascript:alert(1)">bad</a> <a href="https://example.com" target="_blank">good</a> <span style="background-color: yellow">highlight</span></p>',
    ]);

    Sanctum::actingAs($this->admin);

    $response = $this->getJson("/api/v1/admin/news/{$article->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $article->id)
        ->assertJsonPath('data.author.id', $this->admin->id);

    $description = (string) $response->json('data.description');

    expect($description)
        ->toContain('<h2>Visible Heading</h2>')
        ->toContain('<mark>highlight</mark>')
        ->toContain('rel="noopener noreferrer nofollow"')
        ->not->toContain('<script')
        ->not->toContain('javascript:');
});

test('admin can update a news article', function () {
    $article = NewsArticle::factory()->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->admin);

    $this->putJson("/api/v1/admin/news/{$article->id}", [
        'title' => 'Updated Title',
        'status' => 'inactive',
    ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Updated Title')
        ->assertJsonPath('data.status', 'inactive')
        ->assertJsonPath('message', 'News article updated.');
});

test('admin can delete a news article', function () {
    $article = NewsArticle::factory()->create(['author_user_id' => $this->admin->id]);

    Sanctum::actingAs($this->admin);

    $this->deleteJson("/api/v1/admin/news/{$article->id}")
        ->assertOk()
        ->assertJsonPath('message', 'News article deleted.');

    $this->assertDatabaseMissing('news_articles', ['id' => $article->id]);
});

test('store news article validates required fields', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/news', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['title', 'summary']);
});

test('store news article validates image type', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/admin/news', [
        'title' => 'Test',
        'summary' => 'Test summary',
        'picture' => UploadedFile::fake()->create('document.pdf', 100),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['picture']);
});
