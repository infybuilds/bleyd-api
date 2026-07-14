<?php

namespace Tests\Feature\Api\V1;

use App\Models\City;
use App\Models\Region;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PRD-48: tournaments can be filtered by region / province / city so players
 * see events they can actually attend.
 */
class TournamentLocationFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_tournaments_can_be_filtered_by_region_and_city(): void
    {
        $regionA = Region::query()->create(['name' => 'Region A', 'country_code' => 'PH', 'is_active' => true]);
        $regionB = Region::query()->create(['name' => 'Region B', 'country_code' => 'PH', 'is_active' => true]);
        $cityA = City::query()->create(['region_id' => $regionA->id, 'name' => 'City A', 'is_active' => true]);
        $cityB = City::query()->create(['region_id' => $regionB->id, 'name' => 'City B', 'is_active' => true]);

        $organizer = User::factory()->create();

        $here = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Region A Cup',
            'status' => 'registration_open',
            'region_id' => $regionA->id,
            'city_id' => $cityA->id,
        ]);
        $there = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Region B Cup',
            'status' => 'registration_open',
            'region_id' => $regionB->id,
            'city_id' => $cityB->id,
        ]);

        Sanctum::actingAs(User::factory()->create());

        // Region filter.
        $byRegion = collect(
            $this->getJson("/api/v1/tournaments?region_id={$regionA->id}&per_page=100")
                ->assertOk()
                ->json('data')
        );
        $this->assertTrue($byRegion->contains(fn (array $t): bool => (int) $t['id'] === $here->id));
        $this->assertFalse($byRegion->contains(fn (array $t): bool => (int) $t['id'] === $there->id));

        // City filter.
        $byCity = collect(
            $this->getJson("/api/v1/tournaments?city_id={$cityB->id}&per_page=100")
                ->assertOk()
                ->json('data')
        );
        $this->assertTrue($byCity->contains(fn (array $t): bool => (int) $t['id'] === $there->id));
        $this->assertFalse($byCity->contains(fn (array $t): bool => (int) $t['id'] === $here->id));
    }
}
