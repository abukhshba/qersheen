<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\TransactionType;
use Illuminate\Validation\Rule;

class TransactionRequest extends ApiRequest
{
    public function rules(): array
    {
        $uid = $this->user()->id;
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'account_id' => [$required, 'integer', Rule::exists('accounts', 'id')->where('user_id', $uid)],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where(
                fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $uid)
            )],
            'type' => [$required, Rule::enum(TransactionType::class)],
            'amount_minor' => [$required, 'integer', 'min:1', 'max:999999999999'],
            'notes' => ['nullable', 'string', 'max:500'],
            'occurred_at' => ['sometimes', 'date'],
            'client_uuid' => ['sometimes', 'uuid'],
        ];
    }
}
