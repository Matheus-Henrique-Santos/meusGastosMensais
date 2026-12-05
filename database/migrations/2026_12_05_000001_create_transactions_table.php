<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // An account with history is archived, never deleted.
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 10);
            // Signed cents: positive comes in, negative goes out.
            $table->bigInteger('amount');
            $table->date('occurred_on');
            $table->string('description', 140);
            $table->boolean('paid')->default(true);
            // Both legs of a transfer share this id and are written and deleted together.
            $table->uuid('transfer_id')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'occurred_on']);
            $table->index(['account_id', 'paid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
