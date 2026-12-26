<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AiController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BudgetController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DebtController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Middleware\EnsureProOrTrial;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('register', [AuthController::class, 'register'])->name('auth.register');
            Route::post('login', [AuthController::class, 'login'])->name('auth.login');
        });
        Route::middleware('auth:sanctum')->group(function () {
            Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::get('me', [AuthController::class, 'me'])->name('auth.me');
            Route::put('me', [AuthController::class, 'updateProfile'])->name('auth.profile');
            Route::put('password', [AuthController::class, 'changePassword'])->middleware('throttle:auth')->name('auth.password');
        });
    });

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::get('dashboard/summary', [DashboardController::class, 'summary'])->name('dashboard.summary');
        Route::get('dashboard/expenses', [DashboardController::class, 'expenses'])->name('dashboard.expenses');
        Route::get('subscription', [SubscriptionController::class, 'show'])->name('subscription.show');
        Route::get('debts', [DebtController::class, 'index'])->name('debts.index');
        Route::post('debts', [DebtController::class, 'store'])->name('debts.store');
        Route::get('debts/{id}', [DebtController::class, 'show'])->whereNumber('id')->name('debts.show');
        Route::post('debts/{id}/entries', [DebtController::class, 'storeEntry'])->whereNumber('id')->name('debts.entries.store');
        Route::delete('debts/{id}/entries/{entryId}', [DebtController::class, 'destroyEntry'])
            ->whereNumber(['id', 'entryId'])->name('debts.entries.destroy');

        Route::post('transactions/sync', [TransactionController::class, 'sync'])->name('transactions.sync');

        Route::apiResource('accounts', AccountController::class)->parameters(['accounts' => 'id']);
        Route::apiResource('categories', CategoryController::class)->parameters(['categories' => 'id']);
        Route::apiResource('transactions', TransactionController::class)->parameters(['transactions' => 'id']);
        Route::apiResource('budgets', BudgetController::class)->parameters(['budgets' => 'id']);

        Route::prefix('ai')->name('ai.')->middleware([EnsureProOrTrial::class, 'throttle:ai'])->group(function () {
            Route::get('weekly-summary', [AiController::class, 'weeklySummary'])->name('weekly-summary');
            Route::post('suggest-category', [AiController::class, 'suggestCategory'])->name('suggest-category');
        });
    });
});
