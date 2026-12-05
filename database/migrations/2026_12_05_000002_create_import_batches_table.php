<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('filename');
            $table->string('format', 4);
            $table->unsignedInteger('lines_count');
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('import_batch_id')->nullable()->after('transfer_id')->constrained()->nullOnDelete();
            // "f:" + hash of the bank's FITID, or "h:" + hash of date, amount, description and
            // occurrence in the file. Unique per account, so importing a statement twice is harmless
            // even when two imports race.
            $table->string('import_key', 66)->nullable()->after('import_batch_id');

            $table->unique(['account_id', 'import_key']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'import_key']);
            $table->dropConstrainedForeignId('import_batch_id');
            $table->dropColumn('import_key');
        });

        Schema::dropIfExists('import_batches');
    }
};
