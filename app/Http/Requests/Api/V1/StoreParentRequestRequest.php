<?php

namespace App\Http\Requests\Api\V1;

use App\Models\ParentRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreParentRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'request_type' => (string) $this->input('request_type', ParentRequest::TYPE_PARENT_ACCESS),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'request_type' => ['sometimes', Rule::in([
                ParentRequest::TYPE_PARENT_ACCESS,
                ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            ])],
            'id_front_image' => ['required', 'file', 'image', 'max:2048'],
            'id_back_image' => ['nullable', 'file', 'image', 'max:2048'],
        ];
    }
}
