<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('households', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestamps();
        });

        Schema::create('household_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            // One household per person keeps "what can I see" a single lookup.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestamps();
        });

        Schema::create('household_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->cascadeOnDelete();
            $table->string('email');
            $table->string('role', 16);
            // Only the SHA-256 of the token is kept: a leaked table does not open any door.
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            $table->index(['household_id', 'email']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            // Set: the account is visible to the owner's household. Cleared when the owner leaves.
            $table->foreignId('household_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });

        Schema::table('transactions', function (Blueprint $table) {
            // Who typed it in; null for imports, bank syncs and recurrences.
            $table->foreignId('created_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });

        DB::statement("alter table household_members add constraint household_members_role_check check (role in ('owner', 'member', 'viewer'))");
        DB::statement("alter table household_invitations add constraint household_invitations_role_check check (role in ('member', 'viewer'))");
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropConstrainedForeignId('created_by'));
        Schema::table('accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('household_id'));
        Schema::dropIfExists('household_invitations');
        Schema::dropIfExists('household_members');
        Schema::dropIfExists('households');
    }
};
