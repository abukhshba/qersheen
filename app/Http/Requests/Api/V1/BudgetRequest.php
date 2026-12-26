<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BudgetRequest extends ApiRequest
{
    public function rules(): array
    {
        $uid = $this->user()->id;
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')
                ->where(fn ($q) => $q->where('type', 'expense')->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $uid)))],
            'month' => [$required, 'date_format:Y-m'],
            'limit_minor' => [$required, 'integer', 'min:1', 'max:999999999999'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $current = $this->route('id') ? $this->user()->budgets()->find($this->route('id')) : null;
            $month = $this->input('month', $current?->month);
            $categoryId = $this->has('category_id') ? $this->input('category_id') : $current?->category_id;

            $exists = $this->user()->budgets()
                ->where('month', $month)
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId), fn ($q) => $q->whereNull('category_id'))
                ->when($current, fn ($q) => $q->whereKeyNot($current->id))
                ->exists();

            if ($exists) {
                $validator->errors()->add('category_id', 'فيه ميزانية متسجلة للفئة دي في نفس الشهر.');
            }
        }];
    }
}
