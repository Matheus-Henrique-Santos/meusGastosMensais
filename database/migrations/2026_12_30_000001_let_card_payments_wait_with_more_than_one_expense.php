<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One payment of a card may be any of a few expenses of the same amount (the power bill
        // debited on the same day): each pair waits on its own, and the ones the person left
        // apart stay, so that no sync nor the next candidate offers them again.
        Schema::table('pending_card_joins', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable()->after('expense_id');
            $table->unique(['credit_id', 'expense_id']);
            $table->dropUnique(['credit_id']);
        });
    }

    public function down(): void
    {
        // Back to one pair per payment: the ones left apart and all but the oldest of each go.
        DB::table('pending_card_joins')->whereNotNull('dismissed_at')->delete();
        DB::table('pending_card_joins')
            ->whereNotIn('id', DB::table('pending_card_joins')->selectRaw('min(id)')->groupBy('credit_id'))
            ->delete();

        Schema::table('pending_card_joins', function (Blueprint $table) {
            $table->unique('credit_id');
            $table->dropUnique(['credit_id', 'expense_id']);
            $table->dropColumn('dismissed_at');
        });
    }
};
