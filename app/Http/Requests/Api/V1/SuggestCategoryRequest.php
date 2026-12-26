<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\TransactionType;
use Illuminate\Validation\Rule;

class SuggestCategoryRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'min:2', 'max:200'],
            'type' => ['nullable', Rule::enum(TransactionType::class)],
        ];
    }
}
