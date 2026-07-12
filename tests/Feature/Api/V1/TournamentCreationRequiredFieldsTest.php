<?php

namespace Tests\Feature\Api\V1;

use App\Models\City;
use App\Models\OrganizerGrant;
use App\Models\Province;
use App\Models\Region;
use App\Models\TournamentCategory;
use App\Models\TournamentFormat;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * PRD-26: a banner image AND region/province/city are required to PUBLISH a tournament. Drafts stay
 * exempt so organizers can save incomplete work. These assertions target validation, which runs
 * before the creation-fee charge, so they need no wallet funding (except the happy-path case).
 */
class TournamentCreationRequiredFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function organizer(): User
    {
        Role::findOrCreate('organizer', 'sanctum');
        $user = User::factory()->create();
        $user->assignRole('organizer');
        OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'valid_until' => now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
        ]);

        return $user;
    }

    /**
     * @return array<string, int>
     */
    private function taxonomy(): array
    {
        return [
            'category_id' => TournamentCategory::query()->create(['name' => 'Open', 'status' => 'active'])->id,
            'type_id' => TournamentType::query()->create(['name' => 'Official'])->id,
            'format_id' => TournamentFormat::query()->create(['name' => 'Swiss'])->id,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function location(): array
    {
        $region = Region::query()->create(['name' => 'Region PRD26']);
        $province = Province::query()->create(['region_id' => $region->id, 'name' => 'Province PRD26']);
        $city = City::query()->create(['region_id' => $region->id, 'province_id' => $province->id, 'name' => 'City PRD26']);

        return ['region_id' => $region->id, 'province_id' => $province->id, 'city_id' => $city->id];
    }

    private function realPngUpload(): UploadedFile
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M8AAAMBAQDJ/pLvAAAAAElFTkSuQmCC'
        );
        $path = tempnam(sys_get_temp_dir(), 'ban').'.png';
        file_put_contents($path, $png);

        return new UploadedFile($path, 'banner.png', 'image/png', null, true);
    }

    public function test_publishing_without_a_banner_is_rejected(): void
    {
        Sanctum::actingAs($this->organizer());

        $this->postJson('/api/v1/tournaments', [
            ...$this->taxonomy(),
            ...$this->location(),
            'title' => 'No Banner Cup',
            'status' => 'registration_open',
        ])->assertStatus(422)->assertJsonValidationErrors('banner');
    }

    public function test_publishing_without_location_is_rejected(): void
    {
        Sanctum::actingAs($this->organizer());

        $this->post('/api/v1/tournaments', [
            ...$this->taxonomy(),
            'title' => 'No Location Cup',
            'status' => 'registration_open',
            'banner' => $this->realPngUpload(),
        ])->assertStatus(422)->assertJsonValidationErrors(['region_id', 'province_id', 'city_id']);
    }

    public function test_publishing_defaults_when_status_absent_also_requires_banner_and_location(): void
    {
        Sanctum::actingAs($this->organizer());

        // No status provided → treated as a publish, so the requirements apply.
        $this->postJson('/api/v1/tournaments', [
            ...$this->taxonomy(),
            'title' => 'Default Status Cup',
        ])->assertStatus(422)->assertJsonValidationErrors(['banner', 'region_id', 'province_id', 'city_id']);
    }

    public function test_draft_creation_is_exempt_from_banner_and_location(): void
    {
        Storage::fake('public');
        $organizer = $this->organizer();
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 100_000]);
        Sanctum::actingAs($organizer);

        $this->postJson('/api/v1/tournaments', [
            ...$this->taxonomy(),
            'title' => 'Draft Skeleton Cup',
            'status' => 'draft',
        ])->assertCreated();
    }

    public function test_full_publish_with_banner_and_location_succeeds(): void
    {
        Storage::fake('public');
        $organizer = $this->organizer();
        Wallet::query()->create(['user_id' => $organizer->id, 'balance_bz_minor' => 100_000]);
        Sanctum::actingAs($organizer);

        $this->post('/api/v1/tournaments', [
            ...$this->taxonomy(),
            ...$this->location(),
            'title' => 'Complete Cup',
            'status' => 'registration_open',
            'banner' => $this->realPngUpload(),
        ])->assertCreated();
    }
}
