<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->bigInteger('balance_bz_minor')->default(0);
            $table->timestamps();
        });

        Schema::create('wallet_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('value');
            $table->timestamps();
        });

        Schema::create('wallet_top_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('wallet_id')->constrained('wallets')->cascadeOnDelete();
            $table->bigInteger('amount_php_minor');
            $table->bigInteger('amount_bz_minor');
            $table->enum('status', ['pending', 'paid', 'failed', 'expired', 'cancelled'])->default('pending');
            $table->string('reference')->unique();
            $table->string('provider')->default('paymongo');
            $table->string('provider_checkout_id')->nullable()->index();
            $table->string('provider_payment_id')->nullable()->index();
            $table->json('provider_payload')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('wallet_withdrawal_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('wallet_id')->constrained('wallets')->cascadeOnDelete();
            $table->bigInteger('amount_bz_minor');
            $table->decimal('fee_rate_percent', 8, 4)->default(0);
            $table->bigInteger('fee_bz_minor')->default(0);
            $table->bigInteger('net_bz_minor')->default(0);
            $table->string('gcash_account_name');
            $table->string('gcash_mobile_number');
            $table->text('user_notes')->nullable();
            $table->text('admin_notes')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained('wallets')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('type', ['credit', 'debit']);
            $table->string('category');
            $table->bigInteger('amount_bz_minor');
            $table->bigInteger('balance_before_bz_minor');
            $table->bigInteger('balance_after_bz_minor');
            $table->nullableMorphs('source');
            $table->string('reference')->unique();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['category', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallet_withdrawal_requests');
        Schema::dropIfExists('wallet_top_ups');
        Schema::dropIfExists('wallet_settings');
        Schema::dropIfExists('wallets');
    }
};
