<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Rule;

class DebtEntryRequest extends ApiRequest
{
    public function rules(): array
    {
        $cash = in_array($this->input('entry_type'), ['borrow', 'repay', 'lend', 'collect'], true);

        return [
            'client_uuid' => ['required', 'uuid'],
            'entry_type' => ['required', Rule::in(['borrow', 'repay', 'lend', 'collect', 'charge'])],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'account_id' => [$cash ? 'required' : 'nullable', 'integer',
                Rule::exists('accounts', 'id')->where('user_id', $this->user()->id)],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['account_id.required' => 'اختار الحساب اللي الفلوس خرجت منه أو دخلت فيه.'];
    }
}
