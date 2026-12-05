<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // Credit cards only. Days past the end of a short month fall on its last day.
            $table->unsignedTinyInteger('closing_day')->nullable()->after('opening_balance');
            $table->unsignedTinyInteger('due_day')->nullable()->after('closing_day');
            $table->bigInteger('credit_limit')->nullable()->after('due_day');
        });

        DB::statement("alter table accounts add constraint accounts_credit_card_billing check (
            type <> 'credit_card'
            or (closing_day between 1 and 31 and due_day between 1 and 31 and credit_limit >= 0)
        )");

        Schema::create('credit_card_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            // The month the invoice closes in ("competência"), always the 1st.
            $table->date('reference_month');
            $table->date('closing_on');
            $table->date('due_on');
            $table->timestamps();

            $table->unique(['account_id', 'reference_month']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            // Card purchases and refunds, and the card leg of an invoice payment.
            $table->foreignId('invoice_id')->nullable()->after('import_key')->constrained('credit_card_invoices')->restrictOnDelete();
            // Instalments of one purchase share the group; number is 1-based.
            $table->uuid('installment_group')->nullable()->after('invoice_id')->index();
            $table->unsignedSmallInteger('installment_number')->nullable()->after('installment_group');
            $table->unsignedSmallInteger('installment_count')->nullable()->after('installment_number');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_id');
            $table->dropColumn(['installment_group', 'installment_number', 'installment_count']);
        });

        Schema::dropIfExists('credit_card_invoices');

        DB::statement('alter table accounts drop constraint accounts_credit_card_billing');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['closing_day', 'due_day', 'credit_limit']);
        });
    }
};
