<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletSetting;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Models\WalletWithdrawalRequest;
use App\Notifications\WalletWithdrawalProcessedNotification;
use App\Services\Wallet\WalletService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_view_wallet(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.user_id', $player->id)
            ->assertJsonPath('data.balance_bz', '0.00')
            ->assertJsonPath('data.available_bz', '0.00')
            ->assertJsonPath('data.minimum_top_up_php', '50.00')
            ->assertJsonPath('data.minimum_withdrawal_bz', '50.00')
            ->assertJsonPath('data.currency', 'BZ');

        $this->assertDatabaseHas('wallets', [
            'user_id' => $player->id,
            'balance_bz_minor' => 0,
        ]);
    }

    public function test_wallet_show_reflects_configured_minimum_withdrawal(): void
    {
        $this->seed(RbacSeeder::class);

        WalletSetting::query()->create([
            'key' => WalletSetting::MINIMUM_WITHDRAWAL_BZ,
            'value' => '75.00',
        ]);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/wallet')
            ->assertSuccessful()
            ->assertJsonPath('data.minimum_withdrawal_bz', '75.00');
    }

    public function test_wallet_minimum_top_up_falls_back_when_configured_value_is_zero(): void
    {
        $this->seed(RbacSeeder::class);

        WalletSetting::query()->create([
            'key' => WalletSetting::MINIMUM_TOP_UP_PHP,
            'value' => '0.00',
        ]);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.minimum_top_up_php', '50.00');

        $this->postJson('/api/v1/wallet/top-ups', [
            'amount_php' => '25.00',
        ], ['Idempotency-Key' => 'wallet-minimum-zero-test-key'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_php']);
    }

    public function test_wallet_minimum_top_up_uses_config_fallback_when_setting_is_missing(): void
    {
        $this->seed(RbacSeeder::class);

        config(['wallet.minimum_top_up_php' => '125.00']);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.minimum_top_up_php', '125.00');

        $this->postJson('/api/v1/wallet/top-ups', [
            'amount_php' => '75.00',
        ], ['Idempotency-Key' => 'wallet-config-fallback-test-key'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_php']);
    }

    public function test_user_can_submit_withdrawal_with_configured_fee(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 100000,
        ]);
        WalletSetting::query()->create([
            'key' => WalletSetting::WITHDRAWAL_FEE_RATE_PERCENT,
            'value' => '2.5000',
        ]);

        Sanctum::actingAs($player);

        $this->postJson('/api/v1/wallet/withdrawals', [
            'amount_bz' => '100.00',
            'bank_name' => 'GCash',
            'account_name' => 'Juan Dela Cruz',
            'account_number' => '09171234567',
            'user_notes' => 'For weekly cashout',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', WalletWithdrawalRequest::STATUS_PENDING)
            ->assertJsonPath('data.amount_bz', '100.00')
            ->assertJsonPath('data.fee_rate_percent', '2.5000')
            ->assertJsonPath('data.fee_bz', '2.50')
            ->assertJsonPath('data.net_bz', '97.50');

        $this->assertDatabaseHas('wallet_withdrawal_requests', [
            'wallet_id' => $wallet->id,
            'user_id' => $player->id,
            'amount_bz_minor' => 10000,
            'fee_bz_minor' => 250,
            'net_bz_minor' => 9750,
            'status' => WalletWithdrawalRequest::STATUS_PENDING,
        ]);

        // PRD-38: the funds are held (debited) immediately on request.
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 90000,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_WITHDRAWAL_HOLD,
            'amount_bz_minor' => 10000,
            'balance_before_bz_minor' => 100000,
            'balance_after_bz_minor' => 90000,
        ]);

        $this->getJson('/api/v1/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance_bz', '900.00')
            ->assertJsonPath('data.available_bz', '900.00')
            // PRD-40: the processing-fee rate is exposed so the player can preview the net payout.
            ->assertJsonPath('data.withdrawal_fee_rate_percent', '2.5000');
    }

    public function test_pending_withdrawals_prevent_over_withdrawal(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 10000,
        ]);

        Sanctum::actingAs($player);

        // PRD-38: first request holds 80.00, dropping the real balance to 20.00.
        $this->postJson('/api/v1/wallet/withdrawals', [
            'amount_bz' => '80.00',
            'bank_name' => 'GCash',
            'account_name' => 'Juan Dela Cruz',
            'account_number' => '09171234567',
        ])->assertCreated();

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 2000,
        ]);

        // A second request for 30.00 now exceeds the remaining held-down balance.
        $this->postJson('/api/v1/wallet/withdrawals', [
            'amount_bz' => '30.00',
            'bank_name' => 'GCash',
            'account_name' => 'Juan Dela Cruz',
            'account_number' => '09171234567',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_bz']);
    }

    public function test_user_can_create_top_up_checkout_with_configured_payment_methods(): void
    {
        $this->seed(RbacSeeder::class);
        config([
            'services.paymongo.secret_key' => 'test-secret',
            'services.paymongo.top_up_payment_methods' => ['gcash', 'qrph'],
        ]);

        WalletSetting::query()->create([
            'key' => WalletSetting::MINIMUM_TOP_UP_PHP,
            'value' => '75.00',
        ]);

        Http::fake([
            '*' => Http::response([
                'data' => [
                    'id' => 'cs_test_123',
                    'attributes' => [
                        'checkout_url' => 'https://paymongo.test/checkout/cs_test_123',
                    ],
                ],
            ], 200),
        ]);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $idempotencyKey = 'wallet-checkout-test-key-123';

        $this->postJson('/api/v1/wallet/top-ups', [
            'amount_php' => '500.00',
        ], ['Idempotency-Key' => $idempotencyKey])
            ->assertCreated()
            ->assertJsonPath('data.provider_checkout_id', 'cs_test_123')
            ->assertJsonPath('data.checkout_url', 'https://paymongo.test/checkout/cs_test_123');

        $this->postJson('/api/v1/wallet/top-ups', [
            'amount_php' => '500.00',
        ], ['Idempotency-Key' => $idempotencyKey])
            ->assertCreated()
            ->assertJsonPath('data.provider_checkout_id', 'cs_test_123')
            ->assertJsonPath('data.checkout_url', 'https://paymongo.test/checkout/cs_test_123');

        $this->assertDatabaseCount('wallet_top_ups', 1);
        Http::assertSentCount(1);

        Http::assertSent(function (Request $request) use ($idempotencyKey): bool {
            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/checkout_sessions')
                && $request->hasHeader('Idempotency-Key', $idempotencyKey)
                && data_get($request->data(), 'data.attributes.payment_method_types') === ['gcash', 'qrph'];
        });

        $this->postJson('/api/v1/wallet/top-ups', [
            'amount_php' => '600.00',
        ], ['Idempotency-Key' => $idempotencyKey])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    }

    public function test_user_cannot_submit_top_up_below_configured_minimum(): void
    {
        $this->seed(RbacSeeder::class);
        WalletSetting::query()->create([
            'key' => WalletSetting::MINIMUM_TOP_UP_PHP,
            'value' => '75.00',
        ]);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->postJson('/api/v1/wallet/top-ups', [
            'amount_php' => '50.00',
        ], ['Idempotency-Key' => 'wallet-below-minimum-test-key'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_php']);
    }

    public function test_ambiguous_paymongo_connection_failure_reuses_the_pending_attempt(): void
    {
        config(['services.paymongo.secret_key' => 'test-secret']);
        Http::fake([
            '*' => Http::sequence()
                ->pushFailedConnection('Connection timed out after PayMongo may have accepted the request.')
                ->push([
                    'data' => [
                        'id' => 'cs_recovered_123',
                        'attributes' => [
                            'checkout_url' => 'https://paymongo.test/checkout/cs_recovered_123',
                        ],
                    ],
                ]),
        ]);

        $player = User::factory()->create();
        $payload = [
            'amount_php' => '500.00',
            'idempotency_key' => 'wallet-timeout-retry-test-key',
        ];
        $walletService = app(WalletService::class);

        try {
            $walletService->createTopUpCheckout($player, $payload);
            $this->fail('The first PayMongo request should have failed with an ambiguous connection error.');
        } catch (ConnectionException) {
            $this->assertDatabaseHas('wallet_top_ups', [
                'user_id' => $player->id,
                'idempotency_key' => $payload['idempotency_key'],
                'status' => WalletTopUp::STATUS_PENDING,
                'provider_checkout_id' => null,
            ]);
        }

        $topUp = $walletService->createTopUpCheckout($player, $payload);

        $this->assertSame('cs_recovered_123', $topUp->provider_checkout_id);
        $this->assertSame('https://paymongo.test/checkout/cs_recovered_123', $topUp->checkout_url);
        $this->assertDatabaseCount('wallet_top_ups', 1);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader(
            'Idempotency-Key',
            $payload['idempotency_key']
        ));
    }

    public function test_admin_can_approve_withdrawal_and_debit_wallet_once(): void
    {
        $this->seed(RbacSeeder::class);
        Notification::fake();
        Storage::fake('local');

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 50000,
        ]);
        $withdrawal = WalletWithdrawalRequest::query()->create([
            'user_id' => $player->id,
            'wallet_id' => $wallet->id,
            'amount_bz_minor' => 12500,
            'fee_rate_percent' => 1.5,
            'fee_bz_minor' => 188,
            'net_bz_minor' => 12312,
            'bank_name' => 'GCash',
            'account_name' => 'Juan Dela Cruz',
            'account_number' => '09171234567',
            'status' => WalletWithdrawalRequest::STATUS_PENDING,
        ]);

        Sanctum::actingAs($admin);

        $this->post("/api/v1/admin/wallet/withdrawals/{$withdrawal->id}/approve", [
            'payout_sender_name' => 'Bleyd PH',
            'payout_sender_mobile' => '+639171234567',
            'payout_reference' => 'GCASH-123',
            'admin_notes' => 'Sent via GCash.',
            'payout_receipt' => UploadedFile::fake()->image('receipt.jpg'),
        ])
            ->assertOk()
            ->assertJsonPath('data.status', WalletWithdrawalRequest::STATUS_APPROVED)
            ->assertJsonPath('data.payout_sender_name', 'Bleyd PH')
            ->assertJsonPath('data.payout_sender_mobile', '+639171234567')
            ->assertJsonPath('data.payout_reference', 'GCASH-123')
            ->assertJsonPath('data.reviewed_by_user_id', $admin->id);

        $storedWithdrawal = $withdrawal->fresh();
        $this->assertNotNull($storedWithdrawal->payout_receipt_path);
        Storage::disk('local')->assertExists($storedWithdrawal->payout_receipt_path);
        Notification::assertSentTo($player, WalletWithdrawalProcessedNotification::class);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 37500,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'user_id' => $player->id,
            'actor_user_id' => $admin->id,
            'type' => WalletTransaction::TYPE_DEBIT,
            'category' => WalletTransaction::CATEGORY_WITHDRAWAL,
            'amount_bz_minor' => 12500,
            'balance_before_bz_minor' => 50000,
            'balance_after_bz_minor' => 37500,
        ]);

        $this->postJson("/api/v1/admin/wallet/withdrawals/{$withdrawal->id}/reject", [
            'rejection_reason' => 'Already processed.',
        ])->assertUnprocessable();
    }

    public function test_non_admin_cannot_access_admin_wallet_endpoints(): void
    {
        $this->seed(RbacSeeder::class);

        $player = User::factory()->create();
        $player->assignRole('player');

        Sanctum::actingAs($player);

        $this->getJson('/api/v1/admin/wallet/overview')->assertForbidden();
        $this->getJson('/api/v1/admin/wallet/withdrawals')->assertForbidden();
        $this->patchJson('/api/v1/admin/wallet/settings', [
            'withdrawal_fee_rate_percent' => 3,
            'minimum_top_up_php' => 100,
        ])->assertForbidden();
    }

    public function test_admin_can_update_wallet_settings(): void
    {
        $this->seed(RbacSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $this->patchJson('/api/v1/admin/wallet/settings', [
            'withdrawal_fee_rate_percent' => 4.25,
            'minimum_top_up_php' => 125,
        ])
            ->assertOk()
            ->assertJsonPath('data.withdrawal_fee_rate_percent', '4.2500')
            ->assertJsonPath('data.minimum_top_up_php', '125.00');

        $this->getJson('/api/v1/admin/wallet/settings')
            ->assertOk()
            ->assertJsonPath('data.withdrawal_fee_rate_percent', '4.2500')
            ->assertJsonPath('data.minimum_top_up_php', '125.00');
    }

    public function test_admin_wallet_overview_includes_treasury_summary(): void
    {
        $this->seed(RbacSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/wallet/overview')
            ->assertOk()
            ->assertJsonPath('data.treasury_cash_in_php', '0.00')
            ->assertJsonPath('data.treasury_cash_out_php', '0.00')
            ->assertJsonPath('data.treasury_balance_php', '0.00')
            ->assertJsonPath('data.withdrawal_fees_earned_bz', '0.00');
    }

    public function test_paymongo_webhook_rejects_invalid_signature(): void
    {
        $this->seed(RbacSeeder::class);
        config(['services.paymongo.webhook_secret' => 'test-secret']);

        $body = json_encode([
            'data' => [
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                ],
            ],
        ]);

        $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => 'invalid-signature',
            ],
            $body
        )->assertUnauthorized();
    }

    public function test_paymongo_webhook_rejects_requests_when_secret_is_not_configured(): void
    {
        config(['services.paymongo.webhook_secret' => null]);

        $body = json_encode([
            'data' => [
                'id' => 'evt_unsigned',
                'type' => 'event',
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                ],
            ],
        ]);

        $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => 'unsigned',
            ],
            $body
        )->assertUnauthorized();

        $this->assertDatabaseCount('paymongo_webhook_events', 0);
    }

    public function test_paid_webhook_recovers_from_earlier_failed_event_and_is_deduplicated(): void
    {
        $this->seed(RbacSeeder::class);
        config(['services.paymongo.webhook_secret' => 'test-secret']);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 1000,
        ]);
        $topUp = WalletTopUp::query()->create([
            'user_id' => $player->id,
            'wallet_id' => $wallet->id,
            'amount_php_minor' => 2500,
            'amount_bz_minor' => 2500,
            'status' => WalletTopUp::STATUS_PENDING,
            'reference' => 'BLEYDPH-ORDERING',
            'provider' => 'paymongo',
            'provider_checkout_id' => 'cs_ordering',
        ]);

        $failedPayload = [
            'data' => [
                'id' => 'evt_failed_ordering',
                'type' => 'event',
                'attributes' => [
                    'type' => 'checkout_session.payment.failed',
                    'data' => [
                        'id' => 'cs_ordering',
                        'type' => 'checkout_session',
                        'attributes' => [
                            'metadata' => ['wallet_top_up_id' => $topUp->id],
                        ],
                    ],
                ],
            ],
        ];

        $this->postSignedPayMongoWebhook($failedPayload)->assertOk();
        $this->assertDatabaseHas('wallet_top_ups', [
            'id' => $topUp->id,
            'status' => WalletTopUp::STATUS_FAILED,
        ]);

        $paidPayload = [
            'data' => [
                'id' => 'evt_paid_ordering',
                'type' => 'event',
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                    'data' => [
                        'id' => 'cs_ordering',
                        'type' => 'checkout_session',
                        'attributes' => [
                            'status' => 'succeeded',
                            'metadata' => ['wallet_top_up_id' => $topUp->id],
                            'payments' => [['id' => 'pay_ordering']],
                        ],
                    ],
                ],
            ],
        ];

        $this->postSignedPayMongoWebhook($paidPayload)->assertOk();
        $this->postSignedPayMongoWebhook($paidPayload)->assertOk();

        $this->assertDatabaseHas('wallet_top_ups', [
            'id' => $topUp->id,
            'status' => WalletTopUp::STATUS_PAID,
            'provider_payment_id' => 'pay_ordering',
        ]);
        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 3500,
        ]);
        $this->assertSame(1, WalletTransaction::query()
            ->where('source_type', WalletTopUp::class)
            ->where('source_id', $topUp->id)
            ->where('category', WalletTransaction::CATEGORY_TOP_UP)
            ->count());
        $this->assertDatabaseCount('paymongo_webhook_events', 2);
    }

    public function test_paymongo_webhook_credits_wallet_when_signature_is_valid(): void
    {
        $this->seed(RbacSeeder::class);
        config(['services.paymongo.webhook_secret' => 'test-secret']);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 1000,
        ]);
        $topUp = WalletTopUp::query()->create([
            'user_id' => $player->id,
            'wallet_id' => $wallet->id,
            'amount_php_minor' => 2500,
            'amount_bz_minor' => 2500,
            'status' => WalletTopUp::STATUS_PENDING,
            'reference' => 'BLEYDPH-TEST-123',
            'provider' => 'paymongo',
            'provider_checkout_id' => 'cs_test_123',
        ]);

        $payload = [
            'data' => [
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                    'reference_number' => $topUp->reference,
                    'data' => [
                        'id' => 'pay_test_123',
                    ],
                ],
            ],
        ];
        $body = json_encode($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
            ],
            $body
        )->assertOk();

        $this->assertDatabaseHas('wallet_top_ups', [
            'id' => $topUp->id,
            'status' => WalletTopUp::STATUS_PAID,
            'provider_payment_id' => 'pay_test_123',
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 3500,
        ]);

        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'user_id' => $player->id,
            'type' => WalletTransaction::TYPE_CREDIT,
            'category' => WalletTransaction::CATEGORY_TOP_UP,
            'amount_bz_minor' => 2500,
            'balance_before_bz_minor' => 1000,
            'balance_after_bz_minor' => 3500,
        ]);
    }

    public function test_paymongo_webhook_credits_wallet_when_checkout_session_id_matches(): void
    {
        $this->seed(RbacSeeder::class);
        config(['services.paymongo.webhook_secret' => 'test-secret']);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 1000,
        ]);
        $topUp = WalletTopUp::query()->create([
            'user_id' => $player->id,
            'wallet_id' => $wallet->id,
            'amount_php_minor' => 2500,
            'amount_bz_minor' => 2500,
            'status' => WalletTopUp::STATUS_PENDING,
            'reference' => 'BLEYDPH-TEST-456',
            'provider' => 'paymongo',
            'provider_checkout_id' => 'cs_test_456',
        ]);

        $payload = [
            'data' => [
                'id' => 'cs_test_456',
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                    'data' => [
                        'id' => 'pay_test_456',
                    ],
                ],
            ],
        ];
        $body = json_encode($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
            ],
            $body
        )->assertOk();

        $this->assertDatabaseHas('wallet_top_ups', [
            'id' => $topUp->id,
            'status' => WalletTopUp::STATUS_PAID,
            'provider_payment_id' => 'pay_test_456',
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 3500,
        ]);
    }

    public function test_paymongo_webhook_credits_wallet_when_checkout_session_succeeds(): void
    {
        $this->seed(RbacSeeder::class);
        config(['services.paymongo.webhook_secret' => 'test-secret']);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 1000,
        ]);
        $topUp = WalletTopUp::query()->create([
            'user_id' => $player->id,
            'wallet_id' => $wallet->id,
            'amount_php_minor' => 1000,
            'amount_bz_minor' => 1000,
            'status' => WalletTopUp::STATUS_PENDING,
            'reference' => 'BLEYDPH-SWL00B85',
            'provider' => 'paymongo',
            'provider_checkout_id' => 'cs_fba1fd7a17805f8506570167',
        ]);

        $payload = [
            'data' => [
                'id' => 'cs_fba1fd7a17805f8506570167',
                'type' => 'checkout_session',
                'attributes' => [
                    'status' => 'succeeded',
                    'paid_at' => 1781421654,
                    'reference_number' => $topUp->reference,
                    'payments' => [
                        [
                            'id' => 'pay_jNp6inXQ6amaVMf8geLPvcmA',
                        ],
                    ],
                    'payment_intent' => [
                        'payments' => [
                            [
                                'id' => 'pay_jNp6inXQ6amaVMf8geLPvcmA',
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $body = json_encode($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
            ],
            $body
        )->assertOk();

        $this->assertDatabaseHas('wallet_top_ups', [
            'id' => $topUp->id,
            'status' => WalletTopUp::STATUS_PAID,
            'provider_payment_id' => 'pay_jNp6inXQ6amaVMf8geLPvcmA',
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 2000,
        ]);
    }

    public function test_paymongo_webhook_credits_wallet_from_nested_event_payload(): void
    {
        $this->seed(RbacSeeder::class);
        config(['services.paymongo.webhook_secret' => 'test-secret']);

        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => 1000,
        ]);
        $topUp = WalletTopUp::query()->create([
            'user_id' => $player->id,
            'wallet_id' => $wallet->id,
            'amount_php_minor' => 1500,
            'amount_bz_minor' => 1500,
            'status' => WalletTopUp::STATUS_PENDING,
            'reference' => 'BLEYDPH-TEST-789',
            'provider' => 'paymongo',
            'provider_checkout_id' => 'cs_test_789',
        ]);

        $payload = [
            'data' => [
                'id' => 'evt_test_789',
                'type' => 'event',
                'attributes' => [
                    'type' => 'checkout_session.payment.paid',
                    'data' => [
                        'id' => 'cs_test_789',
                        'type' => 'checkout_session',
                        'attributes' => [
                            'status' => 'succeeded',
                            'paid_at' => 1781421654,
                            'payments' => [
                                [
                                    'id' => 'pay_test_789',
                                ],
                            ],
                            'metadata' => [
                                'wallet_top_up_id' => $topUp->id,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $body = json_encode($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
            ],
            $body
        )->assertOk();

        $this->assertDatabaseHas('wallet_top_ups', [
            'id' => $topUp->id,
            'status' => WalletTopUp::STATUS_PAID,
            'provider_payment_id' => 'pay_test_789',
        ]);

        $this->assertDatabaseHas('wallets', [
            'id' => $wallet->id,
            'balance_bz_minor' => 2500,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSignedPayMongoWebhook(array $payload): TestResponse
    {
        $body = json_encode($payload);

        return $this->call(
            'POST',
            '/api/v1/webhooks/paymongo',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYMONGO_SIGNATURE' => hash_hmac('sha256', $body, 'test-secret'),
            ],
            $body
        );
    }
}
