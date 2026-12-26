<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Identity;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends ApiRequest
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
        $id = $this->user()->id;

        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')->ignore($id)],
            'phone' => ['nullable', 'regex:/^01[0125]\d{8}$/', Rule::unique('users', 'phone')->ignore($id)],
            'gender' => ['nullable', Rule::in(['male', 'female'])],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الموبايل لازم يكون رقم مصري صحيح (مثال: 01012345678).',
            'email.unique' => 'الإيميل ده مستخدم في حساب تاني.',
            'phone.unique' => 'رقم الموبايل ده مستخدم في حساب تاني.',
        ];
    }

    public function attributes(): array
    {
        return parent::attributes() + ['gender' => 'النوع'];
    }
}
