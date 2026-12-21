<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Imported entries the person deleted. The import key leaves with the transaction,
        // so it is kept here: the next sync or statement must not write the entry again.
        Schema::create('dismissed_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('import_key', 66);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['account_id', 'import_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dismissed_imports');
    }
};
