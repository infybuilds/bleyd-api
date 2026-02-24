<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Province;
use App\Models\Region;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class LocationController extends Controller
{
    public function regions(): JsonResponse
    {
        $regions = Cache::remember('locations:regions:active:v1', now()->addHour(), static function (): array {
            return Region::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'psgc_code', 'country_code'])
                ->toArray();
        });

        return response()->json(['data' => $regions]);
    }

    public function provinces(Region $region): JsonResponse
    {
        $cacheKey = "locations:regions:{$region->id}:provinces:active:v1";
        $provinces = Cache::remember($cacheKey, now()->addHour(), static function () use ($region): array {
            return Province::query()
                ->where('region_id', $region->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'region_id', 'name', 'psgc_code'])
                ->toArray();
        });

        return response()->json(['data' => $provinces]);
    }

    public function cities(Province $province): JsonResponse
    {
        $cacheKey = "locations:provinces:{$province->id}:cities:active:v1";
        $cities = Cache::remember($cacheKey, now()->addHour(), static function () use ($province): array {
            return $province->cities()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'region_id', 'province_id', 'name', 'psgc_code'])
                ->toArray();
        });

        return response()->json(['data' => $cities]);
    }
}
