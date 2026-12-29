<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A closed connection the person took off the list. The row stays: the import batches,
        // the links and BankSync::broughtElsewhere still refer to it.
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
