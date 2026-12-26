<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Identity;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends ApiRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => Identity::email($this->email),
            'phone' => Identity::phone($this->phone),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:191', 'unique:users,email'],
            'phone' => ['nullable', 'regex:/^01[0125]\d{8}$/', 'unique:users,phone'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الموبايل لازم يكون رقم مصري صحيح (مثال: 01012345678).',
            'email.unique' => 'الإيميل ده مسجّل قبل كده. جرّب تسجّل دخول.',
            'phone.unique' => 'رقم الموبايل ده مسجّل قبل كده. جرّب تسجّل دخول.',
        ];
    }
}
