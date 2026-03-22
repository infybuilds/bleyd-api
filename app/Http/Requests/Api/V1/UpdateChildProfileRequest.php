<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ChildProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateChildProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $childProfile = $this->route('childProfile');
        $childProfileId = $childProfile instanceof ChildProfile ? $childProfile->id : null;

        return [
            'blader_name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('child_profiles', 'blader_name')->ignore($childProfileId),
            ],
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'last_name' => ['sometimes', 'required', 'string', 'max:100'],
            'gender' => ['sometimes', 'required', Rule::in(['male', 'female', 'do_not_specify'])],
            'birthday' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
        ];
    }
}
