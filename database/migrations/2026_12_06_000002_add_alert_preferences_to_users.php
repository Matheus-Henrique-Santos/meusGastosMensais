<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How each member wants to be warned (budget alerts): by e-mail or WhatsApp, and
     * the mobile number WhatsApp needs (DDD + number, digits only).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 11)->nullable()->after('email');
            $table->string('alert_channel', 10)->default('email')->after('phone');
        });

        DB::statement("alter table users add constraint users_alert_channel_check check (alert_channel in ('email', 'whatsapp'))");
        DB::statement("alter table users add constraint users_phone_digits_check check (phone ~ '^[1-9]{2}[0-9]{8,9}$')");
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'alert_channel']);
        });
    }
};
