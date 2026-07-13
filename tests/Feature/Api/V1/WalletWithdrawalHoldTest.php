<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletSetting;
use App\Models\WalletTransaction;
use App\Models\WalletWithdrawalRequest;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletWithdrawalHoldTest extends TestCase
{
    use RefreshDatabase;

    private function seedZeroFee(): void
    {
        WalletSetting::query()->create([
            'key' => WalletSetting::WITHDRAWAL_FEE_RATE_PERCENT,
            'value' => '0.0000',
        ]);
    }

    /**
     * @return array{0: User, 1: Wallet}
     */
    private function playerWithBalance(int $balanceMinor): array
    {
        $player = User::factory()->create();
        $player->assignRole('player');
        $wallet = Wallet::query()->create([
            'user_id' => $player->id,
            'balance_bz_minor' => $balanceMinor,
        ]);

        return [$player, $wallet];
    }

    /**
     * A real 1x1 PNG upload (getimagesize passes without needing the GD extension,
     * unlike UploadedFile::fake()->image()).
     */
    private function realPngUpload(): UploadedFile
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M8AAAMBAQDJ/pLvAAAAAElFTkSuQmCC'
        );
        $path = tempnam(sys_get_temp_dir(), 'wdr').'.png';
        file_put_contents($path, $png);

        return new UploadedFile($path, 'receipt.png', 'image/png', null, true);
    }

    private function requestWithdrawal(User $player, string $amount): WalletWithdrawalRequest
    {
        Sanctum::actingAs($player);

        $this->postJson('/api/v1/wallet/withdrawals', [
            'amount_bz' => $amount,
            'bank_name' => 'GCash',
            'account_name' => 'Juan Dela Cruz',
            'account_number' => '09171234567',
        ])->assertCreated();

        return WalletWithdrawalRequest::query()
            ->where('user_id', $player->id)
            ->latest('id')
            ->firstOrFail();
    }

    public function test_approving_a_held_withdrawal_does_not_debit_again(): void
    {
        $this->seed(RbacSeeder::class);
        $this->seedZeroFee();
        Notification::fake();
        Storage::fake('local');

        [$player, $wallet] = $this->playerWithBalance(50000);
        $withdrawal = $this->requestWithdrawal($player, '125.00');

        // Held on request: balance already reduced, hold leg recorded.
        $this->assertSame(37500, $wallet->fresh()->balance_bz_minor);
        $this->assertDatabaseHas('wallet_transactions', [
            'source_type' => WalletWithdrawalRequest::class,
            'source_id' => $withdrawal->id,
            'category' => WalletTransaction::CATEGORY_WITHDRAWAL_HOLD,
            'amount_bz_minor' => 12500,
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->post("/api/v1/admin/wallet/withdrawals/{$withdrawal->id}/approve", [
            'payout_sender_name' => 'Bleyd PH',
            'payout_sender_mobile' => '+639171234567',
            'payout_reference' => 'GCASH-123',
            'admin_notes' => 'Sent via GCash.',
            'payout_receipt' => $this->realPngUpload(),
        ])
            ->assertOk()
            ->assertJsonPath('data.status', WalletWithdrawalRequest::STATUS_APPROVED);

        // No second debit: balance unchanged from the held value.
        $this->assertSame(37500, $wallet->fresh()->balance_bz_minor);

        // The hold leg is finalized into the payout withdrawal (single row), not duplicated.
        $this->assertDatabaseMissing('wallet_transactions', [
            'source_type' => WalletWithdrawalRequest::class,
            'source_id' => $withdrawal->id,
            'category' => WalletTransaction::CATEGORY_WITHDRAWAL_HOLD,
        ]);
        $this->assertSame(1, WalletTransaction::query()
            ->where('source_type', WalletWithdrawalRequest::class)
            ->where('source_id', $withdrawal->id)
            ->where('category', WalletTransaction::CATEGORY_WITHDRAWAL)
            ->count());
    }

    public function test_approval_succeeds_without_sender_name_or_mobile_when_reference_present(): void
    {
        // PRD-39: sender name/mobile are optional; only the GCash reference (+ receipt) are required.
        $this->seed(RbacSeeder::class);
        $this->seedZeroFee();
        Notification::fake();
        Storage::fake('local');

        [$player] = $this->playerWithBalance(50000);
        $withdrawal = $this->requestWithdrawal($player, '125.00');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->post("/api/v1/admin/wallet/withdrawals/{$withdrawal->id}/approve", [
            'payout_reference' => 'GCASH-999',
            'admin_notes' => 'Sent via GCash.',
            'payout_receipt' => $this->realPngUpload(),
        ])
            ->assertOk()
            ->assertJsonPath('data.status', WalletWithdrawalRequest::STATUS_APPROVED)
            ->assertJsonPath('data.payout_reference', 'GCASH-999')
            ->assertJsonPath('data.payout_sender_name', null)
            ->assertJsonPath('data.payout_sender_mobile', null);

        $this->assertDatabaseHas('wallet_withdrawal_requests', [
            'id' => $withdrawal->id,
            'status' => WalletWithdrawalRequest::STATUS_APPROVED,
            'payout_reference' => 'GCASH-999',
            'payout_sender_name' => null,
            'payout_sender_mobile' => null,
        ]);
    }

    public function test_approval_requires_the_payout_reference(): void
    {
        // PRD-39: the GCash reference is now the required identifier.
        $this->seed(RbacSeeder::class);
        $this->seedZeroFee();
        Notification::fake();
        Storage::fake('local');

        [$player] = $this->playerWithBalance(50000);
        $withdrawal = $this->requestWithdrawal($player, '125.00');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        // Include a valid receipt so the only missing required field is the reference.
        $this->post("/api/v1/admin/wallet/withdrawals/{$withdrawal->id}/approve", [
            'payout_sender_name' => 'Bleyd PH',
            'payout_sender_mobile' => '+639171234567',
            'admin_notes' => 'Sent via GCash.',
            'payout_receipt' => $this->realPngUpload(),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payout_reference']);
    }

    public function test_rejecting_a_held_withdrawal_refunds_the_balance(): void
    {
        $this->seed(RbacSeeder::class);
        $this->seedZeroFee();
        Notification::fake();

        [$player, $wallet] = $this->playerWithBalance(30000);
        $withdrawal = $this->requestWithdrawal($player, '100.00');

        $this->assertSame(20000, $wallet->fresh()->balance_bz_minor);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/wallet/withdrawals/{$withdrawal->id}/reject", [
            'rejection_reason' => 'Invalid GCash details.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', WalletWithdrawalRequest::STATUS_REJECTED);

        // Held funds returned to the wallet, with a traceable refund leg.
        $this->assertSame(30000, $wallet->fresh()->balance_bz_minor);
        $this->assertDatabaseHas('wallet_transactions', [
            'source_type' => WalletWithdrawalRequest::class,
            'source_id' => $withdrawal->id,
            'category' => WalletTransaction::CATEGORY_WITHDRAWAL_REFUND,
            'type' => WalletTransaction::TYPE_CREDIT,
            'amount_bz_minor' => 10000,
            'balance_before_bz_minor' => 20000,
            'balance_after_bz_minor' => 30000,
        ]);
    }
}
