<?php

namespace App\Http\Requests\Api\V1;

use App\Models\City;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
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
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'gender' => ['required', Rule::in(['male', 'female', 'do_not_specify'])],
            'birthday' => ['required', 'date', 'before_or_equal:today'],
            'blader_name' => ['required', 'string', 'max:255', Rule::unique('users', 'blader_name')],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'profile_image' => ['sometimes', 'file', 'image', 'max:5120'],
            'region_id' => ['required', 'integer', Rule::exists('regions', 'id')->where('is_active', true)],
            'province_id' => ['required', 'integer', Rule::exists('provinces', 'id')->where('is_active', true)],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $cityId = (int) $this->input('city_id', 0);
            $regionId = (int) $this->input('region_id', 0);
            $provinceId = (int) $this->input('province_id', 0);
            $city = City::query()
                ->select(['id', 'region_id', 'province_id', 'is_active'])
                ->find($cityId);

            if (! $city) {
                $validator->errors()->add('city_id', 'A valid city is required for registration.');

                return;
            }

            if (! $city->region_id || ! $city->province_id) {
                $validator->errors()->add(
                    'city_id',
                    'Selected city does not have a complete region/province mapping.'
                );

                return;
            }

            if ($regionId > 0 && (int) $city->region_id !== $regionId) {
                $validator->errors()->add('region_id', 'Selected region does not match the selected city.');

                return;
            }

            if ($provinceId > 0 && (int) $city->province_id !== $provinceId) {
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
     * @return array{region_id:int,province_id:int,city_id:int}
     */
    public function resolvedLocation(): array
    {
        return $this->resolvedLocation ?? [
            'region_id' => (int) $this->input('region_id', 0),
            'province_id' => (int) $this->input('province_id', 0),
            'city_id' => (int) $this->input('city_id', 0),
        ];
    }
}
