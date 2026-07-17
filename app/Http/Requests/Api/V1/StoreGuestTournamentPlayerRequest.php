<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreGuestTournamentPlayerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'blader_name' => ['required', 'string', 'min:2', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:tournament_categories,id'],
        ];
    }
}
