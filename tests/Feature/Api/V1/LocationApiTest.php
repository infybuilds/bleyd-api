<?php

namespace Tests\Feature\Api\V1;

use App\Models\City;
use App\Models\Province;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_list_active_regions_only(): void
    {
        Region::query()->create(['name' => 'Z Region', 'is_active' => true]);
        Region::query()->create(['name' => 'A Region', 'is_active' => true]);
        Region::query()->create(['name' => 'Hidden Region', 'is_active' => false]);

        $response = $this->getJson('/api/v1/locations/regions');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'A Region')
            ->assertJsonPath('data.1.name', 'Z Region');
    }

    public function test_can_list_active_provinces_by_region(): void
    {
        $regionA = Region::query()->create(['name' => 'Region A', 'is_active' => true]);
        $regionB = Region::query()->create(['name' => 'Region B', 'is_active' => true]);

        Province::query()->create(['region_id' => $regionA->id, 'name' => 'Alpha', 'is_active' => true]);
        Province::query()->create(['region_id' => $regionA->id, 'name' => 'Beta', 'is_active' => true]);
        Province::query()->create(['region_id' => $regionA->id, 'name' => 'Hidden', 'is_active' => false]);
        Province::query()->create(['region_id' => $regionB->id, 'name' => 'Other Region Province', 'is_active' => true]);

        $response = $this->getJson("/api/v1/locations/regions/{$regionA->id}/provinces");

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Beta');
    }

    public function test_can_list_active_cities_by_province(): void
    {
        $region = Region::query()->create(['name' => 'Region A', 'is_active' => true]);
        $provinceA = Province::query()->create([
            'region_id' => $region->id,
            'name' => 'Province A',
            'is_active' => true,
        ]);
        $provinceB = Province::query()->create([
            'region_id' => $region->id,
            'name' => 'Province B',
            'is_active' => true,
        ]);

        City::query()->create([
            'region_id' => $region->id,
            'province_id' => $provinceA->id,
            'name' => 'City Alpha',
            'is_active' => true,
        ]);
        City::query()->create([
            'region_id' => $region->id,
            'province_id' => $provinceA->id,
            'name' => 'City Hidden',
            'is_active' => false,
        ]);
        City::query()->create([
            'region_id' => $region->id,
            'province_id' => $provinceB->id,
            'name' => 'City Other',
            'is_active' => true,
        ]);

        $response = $this->getJson("/api/v1/locations/provinces/{$provinceA->id}/cities");

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'City Alpha');
    }
}
