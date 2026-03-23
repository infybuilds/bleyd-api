<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreIdUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'id_front_image' => ['required', 'file', 'image', 'max:2048'],
            'id_back_image' => ['nullable', 'file', 'image', 'max:2048'],
        ];
    }
}
