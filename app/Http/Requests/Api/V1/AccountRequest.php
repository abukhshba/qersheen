<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\AccountType;
use Illuminate\Validation\Rule;

class AccountRequest extends ApiRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:100'],
            'type' => [$required, Rule::enum(AccountType::class)],
            'balance_minor' => ['sometimes', 'integer', 'between:-999999999999,999999999999'],
        ];
    }
}
