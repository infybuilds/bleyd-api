<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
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
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $payload = [];
        $login = $this->input('login', $this->input('email'));

        if ($login !== null) {
            $payload['login'] = trim((string) $login);
        }

        if (! $this->has('device_name')) {
            $payload['device_name'] = (string) ($this->userAgent() ?: 'api-client');
        }

        if ($payload !== []) {
            $this->merge($payload);
        }
    }
}
