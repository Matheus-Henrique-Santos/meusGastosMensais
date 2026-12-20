<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dismissed_imports', function (Blueprint $table) {
            // Which import brought the deleted entry, so that it follows the others when they
            // move to another account. Unknown for the ones deleted before this.
            $table->foreignId('import_batch_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('dismissed_imports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_batch_id');
        });
    }
};
