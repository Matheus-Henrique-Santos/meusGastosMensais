<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 40);
            // The provider's id for this consent; webhooks refer to it.
            $table->string('external_id', 120);
            $table->string('status', 20);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'external_id']);
            $table->index('user_id');
        });

        Schema::create('bank_account_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_connection_id')->constrained()->cascadeOnDelete();
            $table->string('external_account_id', 120);
            $table->string('name', 120);
            $table->string('mask', 20);
            // Unlinked external accounts are listed but never synced.
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            // Movements up to this date were read; the next sync re-reads a few days before it.
            $table->date('synced_through')->nullable();
            $table->timestamps();

            $table->unique(['bank_connection_id', 'external_account_id']);
            // One of the person's accounts is fed by at most one external account.
            $table->unique('account_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_account_links');
        Schema::dropIfExists('bank_connections');
    }
};
