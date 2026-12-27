<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A sync of a card brought the payment of an invoice that looks like an expense already
        // in a bank account. They become one transfer only when the person says so.
        Schema::create('pending_card_joins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_connection_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('credit_id')->unique()->constrained('transactions')->cascadeOnDelete();
            $table->foreignId('expense_id')->index()->constrained('transactions')->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_card_joins');
    }
};
