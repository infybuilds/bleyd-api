<?php

namespace App\Http\Requests\Api\V1;

use App\Models\City;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * @var array{region_id:int,province_id:int,city_id:int}|null
     */
    private ?array $resolvedLocation = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $user = $this->user();
        $userId = $user instanceof User ? $user->id : null;

        return [
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'gender' => ['sometimes', Rule::in(['male', 'female', 'do_not_specify'])],
            'username' => [
                'sometimes',
                'string',
                'max:255',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'profile_image' => ['sometimes', 'file', 'image', 'max:5120'],
            'remove_profile_image' => ['sometimes', 'boolean'],
            'region_id' => ['sometimes', 'integer', Rule::exists('regions', 'id')->where('is_active', true)],
            'province_id' => ['sometimes', 'integer', Rule::exists('provinces', 'id')->where('is_active', true)],
            'city_id' => ['sometimes', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $hasLocationFields = $this->hasAny(['region_id', 'province_id', 'city_id']);

            if (! $hasLocationFields) {
                return;
            }

            $regionId = (int) $this->input('region_id', 0);
            $provinceId = (int) $this->input('province_id', 0);
            $cityId = (int) $this->input('city_id', 0);

            if ($regionId <= 0 || $provinceId <= 0 || $cityId <= 0) {
                if ($regionId <= 0) {
                    $validator->errors()->add('region_id', 'Region is required when updating location.');
                }
                if ($provinceId <= 0) {
                    $validator->errors()->add('province_id', 'Province is required when updating location.');
                }
                if ($cityId <= 0) {
                    $validator->errors()->add('city_id', 'City is required when updating location.');
                }

                return;
            }

            $city = City::query()
                ->select(['id', 'region_id', 'province_id', 'is_active'])
                ->find($cityId);

            if (! $city) {
                $validator->errors()->add('city_id', 'A valid city is required.');

                return;
            }

            if (! $city->region_id || ! $city->province_id) {
                $validator->errors()->add(
                    'city_id',
                    'Selected city does not have a complete region/province mapping.'
                );

                return;
            }

            if ((int) $city->region_id !== $regionId) {
                $validator->errors()->add('region_id', 'Selected region does not match the selected city.');

                return;
            }

            if ((int) $city->province_id !== $provinceId) {
                $validator->errors()->add('province_id', 'Selected province does not match the selected city.');

                return;
            }

            $this->resolvedLocation = [
                'region_id' => (int) $city->region_id,
                'province_id' => (int) $city->province_id,
                'city_id' => (int) $city->id,
            ];
        });
    }

    /**
     * @return array{region_id:int,province_id:int,city_id:int}|null
     */
    public function resolvedLocation(): ?array
    {
        return $this->resolvedLocation;
    }
}
