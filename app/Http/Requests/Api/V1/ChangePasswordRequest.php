<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Rules\Password;

class ChangePasswordRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', Password::min(8), 'different:current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.current_password' => 'كلمة السر الحالية مش صحيحة.',
            'password.different' => 'كلمة السر الجديدة لازم تكون مختلفة عن الحالية.',
        ];
    }

    public function attributes(): array
    {
        return parent::attributes() + ['current_password' => 'كلمة السر الحالية', 'password' => 'كلمة السر الجديدة'];
    }
}
