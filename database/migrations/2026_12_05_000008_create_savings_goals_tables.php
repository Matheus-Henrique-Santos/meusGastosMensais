<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->bigInteger('target');
            $table->date('due_on')->nullable();
            // With an account, progress is that account's balance (money moved there by
            // transfers); without one, the sum of contributions recorded by hand.
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::create('savings_goal_contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('savings_goal_id')->constrained()->cascadeOnDelete();
            // Signed cents: a withdrawal from the goal is negative.
            $table->bigInteger('amount');
            $table->date('contributed_on');
            $table->timestamps();

            $table->index(['savings_goal_id', 'contributed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_goal_contributions');
        Schema::dropIfExists('savings_goals');
    }
};
