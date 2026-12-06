<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // The instalment group a credit refunds; unique, so a purchase is credited once.
            $table->uuid('refund_of')->nullable()->unique()->after('installment_count');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['refund_of']);
            $table->dropColumn('refund_of');
        });
    }
};
