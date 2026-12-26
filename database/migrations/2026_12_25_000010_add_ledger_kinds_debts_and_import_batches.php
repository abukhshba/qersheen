<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal additions needed to record debts, receivables and reconciliation adjustments
 * without changing how cash works: every cash movement is still a row in `transactions`
 * (so account balances stay `opening + Σincome − Σexpense`), but `kind` tells the
 * reports which rows are real living income/expense.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('source', 191);
            $table->json('created_category_ids')->nullable();
            $table->json('summary')->nullable();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('transactions', function (Blueprint $table) {
            // regular = living income/expense, debt = cash leg of a loan/repayment/collection,
            // adjustment = documented cash reconciliation. Only `regular` counts in income/expense totals.
            $table->string('kind', 20)->default('regular')->after('type');
            $table->string('import_batch', 64)->nullable()->after('client_uuid');
            $table->index(['user_id', 'kind', 'occurred_at']);
            $table->index('import_batch');
        });

        Schema::create('debts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('direction', 20);               // payable (I owe) | receivable (owed to me)
            $table->boolean('balance_known')->default(true); // false: e.g. a card whose full balance is not recorded
            $table->bigInteger('balance_minor')->nullable(); // Σ entries when known, else null
            $table->string('notes', 500)->nullable();
            $table->string('import_batch', 64)->nullable()->index();
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });

        Schema::create('debt_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The cash leg, if any. Non-cash entries (opening balances, charges added to a debt) have none.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->string('entry_type', 20);  // opening | borrow | repay | lend | collect | charge
            $table->bigInteger('amount_minor'); // signed: + increases what is outstanding, − decreases it
            $table->timestamp('occurred_at');
            $table->string('notes', 500)->nullable();
            $table->uuid('client_uuid')->unique();
            $table->string('import_batch', 64)->nullable()->index();
            $table->timestamps();
            $table->index(['debt_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_entries');
        Schema::dropIfExists('debts');
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'kind', 'occurred_at']);
            $table->dropIndex(['import_batch']);
            $table->dropColumn(['kind', 'import_batch']);
        });
        Schema::dropIfExists('import_batches');
    }
};
