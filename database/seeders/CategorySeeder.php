<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    /**
     * System categories for the Egyptian market. Icons are Ionicons names used by the mobile app.
     * Colors are a muted, earthy set chosen to sit with the brand (banknote green / paper / brass).
     */
    public const CATEGORIES = [
        // expense
        ['name_ar' => 'إيجار', 'name_en' => 'Rent', 'type' => 'expense', 'icon' => 'home', 'color' => '#3D5A80'],
        ['name_ar' => 'كهرباء ومياه', 'name_en' => 'Utilities', 'type' => 'expense', 'icon' => 'flash', 'color' => '#C9922E'],
        ['name_ar' => 'بقالة وخضار', 'name_en' => 'Groceries', 'type' => 'expense', 'icon' => 'cart', 'color' => '#4F7A3A'],
        ['name_ar' => 'مواصلات وبنزين', 'name_en' => 'Transport', 'type' => 'expense', 'icon' => 'car', 'color' => '#2E6F8E'],
        ['name_ar' => 'أقساط وجمعيات', 'name_en' => 'Installments & Gameya', 'type' => 'expense', 'icon' => 'calendar', 'color' => '#7A4E7E'],
        ['name_ar' => 'صحة', 'name_en' => 'Health', 'type' => 'expense', 'icon' => 'medkit', 'color' => '#B5482F'],
        ['name_ar' => 'أكل برّه وكافيهات', 'name_en' => 'Food & Cafes', 'type' => 'expense', 'icon' => 'fast-food', 'color' => '#C8692B'],
        ['name_ar' => 'موبايل وإنترنت', 'name_en' => 'Mobile & Internet', 'type' => 'expense', 'icon' => 'phone-portrait', 'color' => '#3E7C78'],
        ['name_ar' => 'تعليم ودروس', 'name_en' => 'Education', 'type' => 'expense', 'icon' => 'school', 'color' => '#5A6FA8'],
        ['name_ar' => 'لبس وتسوق', 'name_en' => 'Shopping & Clothes', 'type' => 'expense', 'icon' => 'shirt', 'color' => '#A65A73'],
        ['name_ar' => 'ترفيه وخروجات', 'name_en' => 'Entertainment', 'type' => 'expense', 'icon' => 'film', 'color' => '#8A5A9E'],
        ['name_ar' => 'صدقات وزكاة', 'name_en' => 'Charity', 'type' => 'expense', 'icon' => 'heart', 'color' => '#2F7A5B'],
        ['name_ar' => 'مصاريف البيت', 'name_en' => 'Household', 'type' => 'expense', 'icon' => 'construct', 'color' => '#8A6F55'],
        ['name_ar' => 'مصروفات أخرى', 'name_en' => 'Other Expense', 'type' => 'expense', 'icon' => 'ellipsis-horizontal', 'color' => '#6B7468'],
        // income
        ['name_ar' => 'مرتب', 'name_en' => 'Salary', 'type' => 'income', 'icon' => 'briefcase', 'color' => '#1F8A4C'],
        ['name_ar' => 'عمل حر', 'name_en' => 'Freelance', 'type' => 'income', 'icon' => 'laptop', 'color' => '#2E6F8E'],
        ['name_ar' => 'مكافآت وحوافز', 'name_en' => 'Bonus', 'type' => 'income', 'icon' => 'trophy', 'color' => '#B7832A'],
        ['name_ar' => 'قبض جمعية', 'name_en' => 'Gameya Payout', 'type' => 'income', 'icon' => 'people', 'color' => '#7A4E7E'],
        ['name_ar' => 'هدايا وعيديات', 'name_en' => 'Gifts', 'type' => 'income', 'icon' => 'gift', 'color' => '#A65A73'],
        ['name_ar' => 'إيجار مُحصّل', 'name_en' => 'Rental Income', 'type' => 'income', 'icon' => 'key', 'color' => '#3D5A80'],
        ['name_ar' => 'دخل آخر', 'name_en' => 'Other Income', 'type' => 'income', 'icon' => 'cash', 'color' => '#4F7A3A'],
    ];

    public function run(): void
    {
        foreach (self::CATEGORIES as $c) {
            Category::updateOrCreate(['user_id' => null, 'name_en' => $c['name_en'], 'type' => $c['type']], $c);
        }
    }
}
