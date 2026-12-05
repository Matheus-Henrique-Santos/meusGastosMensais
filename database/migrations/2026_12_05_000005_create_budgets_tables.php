<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            // Always the first day of the month the budget is for.
            $table->date('month');
            // Planned spending in cents (positive).
            $table->bigInteger('amount');
            $table->timestamps();

            $table->unique(['category_id', 'month']);
            $table->index(['user_id', 'month']);
        });

        DB::statement('alter table budgets add constraint budgets_amount_positive check (amount > 0)');
        DB::statement('alter table budgets add constraint budgets_month_first_day check (extract(day from month) = 1)');

        // One row per threshold a budget has crossed: the unique index is what makes the
        // alert go out once, even when two entries are saved at the same moment.
        Schema::create('budget_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('threshold');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['budget_id', 'threshold']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('budget_alerts');
        Schema::dropIfExists('budgets');
    }
};
