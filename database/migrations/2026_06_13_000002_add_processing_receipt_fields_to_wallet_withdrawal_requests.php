<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_withdrawal_requests', function (Blueprint $table): void {
            $table->dateTime('processing_due_at')->nullable()->after('status');
            $table->dateTime('processed_at')->nullable()->after('processing_due_at');
            $table->string('payout_sender_name')->nullable()->after('processed_at');
            $table->string('payout_sender_mobile')->nullable()->after('payout_sender_name');
            $table->string('payout_reference')->nullable()->after('payout_sender_mobile');
            $table->string('payout_receipt_path')->nullable()->after('payout_reference');
            $table->text('rejection_reason')->nullable()->after('payout_receipt_path');
            $table->index(['status', 'processing_due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('wallet_withdrawal_requests', function (Blueprint $table): void {
            $table->dropIndex(['status', 'processing_due_at']);
            $table->dropColumn([
                'processing_due_at',
                'processed_at',
                'payout_sender_name',
                'payout_sender_mobile',
                'payout_reference',
                'payout_receipt_path',
                'rejection_reason',
            ]);
        });
    }
};
