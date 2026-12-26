<?php

namespace App\Http\Requests\Api\V1;

class LoginRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
