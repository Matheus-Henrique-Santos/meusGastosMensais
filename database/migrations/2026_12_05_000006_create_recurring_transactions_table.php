<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 10);
            // Unsigned cents; the Ledger applies the sign of the type.
            $table->bigInteger('amount');
            $table->string('description', 140);
            $table->string('frequency', 10);
            // The first occurrence; every other one is computed from it.
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // Occurrences up to this date were already written; the next run starts after it.
            $table->date('generated_through')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'starts_on']);
        });

        DB::statement("alter table recurring_transactions add constraint recurring_transactions_valid check (
            amount > 0 and type in ('income', 'expense') and (ends_on is null or ends_on >= starts_on)
        )");

        Schema::table('transactions', function (Blueprint $table) {
            // Past occurrences stay in the history when the recurrence is deleted.
            $table->foreignId('recurring_id')->nullable()->after('import_key')->constrained('recurring_transactions')->nullOnDelete();
            // One entry per recurrence and date, even if two schedulers run at once.
            $table->unique(['recurring_id', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['recurring_id', 'occurred_on']);
            $table->dropConstrainedForeignId('recurring_id');
        });

        Schema::dropIfExists('recurring_transactions');
    }
};
