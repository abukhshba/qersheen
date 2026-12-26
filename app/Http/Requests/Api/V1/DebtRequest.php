<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Debt;
use Illuminate\Validation\Rule;

class DebtRequest extends ApiRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['name' => trim((string) $this->name)]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100',
                Rule::unique('debts', 'name')->where('user_id', $this->user()->id)],
            'direction' => ['required', Rule::in([Debt::PAYABLE, Debt::RECEIVABLE])],
            'opening_balance_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['name.unique' => 'فيه شخص مسجّل بالاسم ده قبل كده.'];
    }
}
