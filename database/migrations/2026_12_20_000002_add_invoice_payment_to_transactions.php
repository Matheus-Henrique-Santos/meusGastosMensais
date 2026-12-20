<?php

use App\Import\Text;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // A credit on a card that paid its invoice, told from a refund when it was written:
            // the description is the person's to change afterwards.
            $table->boolean('invoice_payment')->default(false)->after('invoice_id');
        });

        DB::table('transactions')
            ->where('type', 'income')
            ->whereIn('account_id', DB::table('accounts')->where('type', 'credit_card')->select('id'))
            ->select(['id', 'description'])
            ->chunkById(500, function ($credits): void {
                $payments = $credits->filter(fn (object $credit): bool => Text::isInvoicePayment((string) $credit->description));

                DB::table('transactions')->whereIn('id', $payments->pluck('id')->all())->update(['invoice_payment' => true]);
            });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('invoice_payment');
        });
    }
};
