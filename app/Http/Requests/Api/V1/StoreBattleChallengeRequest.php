<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBattleChallengeRequest extends FormRequest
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
        return [
            'invite_token' => ['nullable', 'string', 'max:255', 'required_without:username'],
            'username' => ['nullable', 'string', 'max:255', 'required_without:invite_token', Rule::exists('users', 'username')],
            'duel_mode' => ['sometimes', 'string', 'max:100'],
        ];
    }
}
