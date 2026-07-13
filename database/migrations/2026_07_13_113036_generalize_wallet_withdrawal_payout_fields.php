<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Generalize the GCash-only payout fields into bank/e-wallet fields so
     * withdrawals can target any online bank or e-wallet.
     */
    public function up(): void
    {
        Schema::table('wallet_withdrawal_requests', function (Blueprint $table) {
            $table->string('bank_name')->nullable()->after('net_bz_minor');
        });

        // Existing rows were all GCash payouts before this change.
        DB::table('wallet_withdrawal_requests')
            ->whereNull('bank_name')
            ->update(['bank_name' => 'GCash']);

        Schema::table('wallet_withdrawal_requests', function (Blueprint $table) {
            $table->string('bank_name')->nullable(false)->change();
            $table->renameColumn('gcash_account_name', 'account_name');
            $table->renameColumn('gcash_mobile_number', 'account_number');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_withdrawal_requests', function (Blueprint $table) {
            $table->renameColumn('account_name', 'gcash_account_name');
            $table->renameColumn('account_number', 'gcash_mobile_number');
            $table->dropColumn('bank_name');
        });
    }
};
