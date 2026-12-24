<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // An entry that became one side of a card payment loses its category; this is the
            // one it had, given back when the person takes the payment back.
            $table->foreignId('category_before_join_id')->nullable()->after('category_id')
                ->constrained('categories')->nullOnDelete();
        });

        Schema::table('import_batches', function (Blueprint $table) {
            // How many of the imported lines were card invoices being paid (transfers, not expenses).
            $table->unsignedInteger('payments_count')->default(0)->after('skipped_count');
        });
    }

    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn('payments_count');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_before_join_id');
        });
    }
};
