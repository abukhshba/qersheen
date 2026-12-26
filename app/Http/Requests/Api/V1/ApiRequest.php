<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

abstract class ApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ownership is enforced by user-scoped queries in controllers / rules
    }

    public function attributes(): array
    {
        return [
            'name' => 'الاسم', 'email' => 'البريد الإلكتروني', 'phone' => 'رقم الموبايل', 'password' => 'كلمة المرور',
            'login' => 'البريد الإلكتروني أو رقم الموبايل', 'type' => 'النوع', 'account_id' => 'الحساب',
            'category_id' => 'الفئة', 'amount_minor' => 'المبلغ', 'notes' => 'الملاحظات', 'occurred_at' => 'التاريخ',
            'client_uuid' => 'المعرّف', 'month' => 'الشهر', 'limit_minor' => 'حد الميزانية', 'balance_minor' => 'الرصيد',
            'name_ar' => 'الاسم بالعربي', 'name_en' => 'الاسم بالإنجليزي', 'icon' => 'الأيقونة', 'color' => 'اللون',
            'from' => 'من تاريخ', 'to' => 'إلى تاريخ', 'text' => 'النص', 'changes' => 'التغييرات',
        ];
    }
}
