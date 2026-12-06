<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // The form submission that created the entry: sending the same form twice
            // (double click, retried request) records it once. Null for everything else.
            $table->string('submission_key', 64)->nullable()->after('refund_of');
            $table->unique(['user_id', 'submission_key']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'submission_key']);
            $table->dropColumn('submission_key');
        });
    }
};
