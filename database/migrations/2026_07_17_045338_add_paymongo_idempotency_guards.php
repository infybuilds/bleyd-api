<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('wallet_top_ups', function (Blueprint $table): void {
            $table->string('idempotency_key')->nullable()->after('provider');
            $table->text('checkout_url')->nullable()->after('provider_checkout_id');
            $table->unique(['user_id', 'idempotency_key'], 'wallet_top_ups_user_idempotency_unique');
        });

        Schema::create('paymongo_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('event_type')->nullable()->index();
            $table->string('status')->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->json('payload');
            $table->text('last_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paymongo_webhook_events');

        Schema::table('wallet_top_ups', function (Blueprint $table): void {
            $table->dropUnique('wallet_top_ups_user_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'checkout_url']);
        });
    }
};
