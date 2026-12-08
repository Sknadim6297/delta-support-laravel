<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Package;
use App\Models\PackagePurchase;
use App\Models\PackagePurchaseReservation;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Models\WalletLedgerEntry;
use App\Services\PackagePurchaseFunds;
use App\Services\PackagePurchaseService;
use App\Support\SevenPackageLevelIncome;
use App\Support\WalletLedgerDirection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletFundedPackagePurchaseFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'deltasupport.wallet_package_purchase.enabled' => true,
            'deltasupport.wallet_ledger.enabled' => false,
        ]);
    }

    public function test_wallet_form_alias_reserves_without_payment_reference_and_leaves_remainder(): void
    {
        $member = $this->member('10.1000');
        $package = $this->seedPackage('DST-RY-007', 'Delta Share $10', '10.0000');
        $this->seedBrokenPaymentInstructions();

        $key = (string) Str::uuid();
        $this->withSession(['member_context_id' => $member->member_id])
            ->from(route('member.packages.show', $package))
            ->post(route('member.packages.purchase', $package), [
                'funding_source' => 'wallet',
                'funding_wallet' => 'wallet',
                'wallet_idempotency_key' => $key,
            ])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $purchase = PackagePurchase::query()->firstOrFail();
        $this->assertSame(PackagePurchase::PENDING, $purchase->status);
        $this->assertSame(PackagePurchase::FUNDING_WORKING_WALLET, $purchase->funding_source);
        $this->assertSame('10.0000', (string) $purchase->price_usd);
        $this->assertSame('10.0000', (string) $purchase->walletReservation->reserved_amount);
        $this->assertSame('10.1000', (string) $member->fresh()->working_wallet_amount);
        $this->assertSame('0.1000', app(PackagePurchaseFunds::class)->totalAvailable($member->fresh()));
        $this->assertSame(0, WalletLedgerEntry::query()->count());

        $replay = $this->withSession(['member_context_id' => $member->member_id])
            ->post(route('member.packages.purchase', $package), [
                'funding_source' => 'wallet',
                'funding_wallet' => 'wallet',
                'wallet_idempotency_key' => $key,
            ]);
        $replay->assertRedirect();
        $this->assertSame(1, PackagePurchase::query()->count());
        $this->assertSame($purchase->id, PackagePurchase::query()->value('id'));
    }

    public function test_external_bep20_still_requires_payment_reference(): void
    {
        $member = $this->member('100.0000');
        $package = $this->seedPackage('DST-RY-007', 'Delta Share $10', '10.0000');
        $this->enablePayments();

        $this->withSession(['member_context_id' => $member->member_id])
            ->from(route('member.packages.show', $package))
            ->post(route('member.packages.purchase', $package), [
                'funding_source' => 'external',
                'external_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertSessionHasErrors('payment_reference');

        $this->assertSame(0, PackagePurchase::query()->count());

        $this->withSession(['member_context_id' => $member->member_id])
            ->post(route('member.packages.purchase', $package), [
                'funding_source' => 'external',
                'payment_reference' => 'BEP20TXSHARE10',
                'external_idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect();

        $purchase = PackagePurchase::query()->firstOrFail();
        $this->assertSame(PackagePurchase::FUNDING_EXTERNAL, $purchase->funding_source);
        $this->assertSame('BEP20TXSHARE10', $purchase->payment_reference);
        $this->assertNull($purchase->walletReservation);
        $this->assertSame('100.0000', app(PackagePurchaseFunds::class)->totalAvailable($member->fresh()));
    }

    public function test_purchase_page_shows_package_price_not_hardcoded_fifty_instructions(): void
    {
        $member = $this->member('10.1000');
        $package = $this->seedPackage('DST-RY-007', 'Delta Share $10', '10.0000');
        $this->seedBrokenPaymentInstructions();

        $settings = PaymentSetting::current();
        $this->assertSame('50', trim((string) $settings->instructions));
        $this->assertFalse(PaymentSetting::instructionsAreUsable((string) $settings->instructions));
        $this->assertSame(PaymentSetting::USDT_INSTRUCTION, $settings->memberFacingInstructions());
        $this->assertFalse($settings->isReady());

        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.show', $package))
            ->assertOk()
            ->assertSeeText('Amount to reserve: USDT 10.0000')
            ->assertSeeText('Reserve and Submit for Approval')
            ->assertSeeText('Payment Currently Unavailable')
            ->assertDontSeeText('Amount to send: USDT 50');

        $this->enablePayments();
        $this->withSession(['member_context_id' => $member->member_id])
            ->get(route('member.packages.show', $package))
            ->assertOk()
            ->assertSeeText('Amount to send: USDT 10.0000')
            ->assertSeeText('exact USDT package amount')
            ->assertDontSeeText('Amount to send: USDT 50.0000');
    }

    public function test_wallet_flow_works_for_all_seven_packages_with_exact_prices(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $service = app(PackagePurchaseService::class);
        $funds = app(PackagePurchaseFunds::class);

        foreach (SevenPackageLevelIncome::packages() as $code => $chart) {
            $member = $this->member(bcadd($chart['price'], '0.1000', 4), '0.0000', 'ST7'.substr(md5($code), 0, 5));
            $package = $this->seedPackage($code, $chart['name'], $chart['price']);
            $key = (string) Str::uuid();

            $this->withSession(['member_context_id' => $member->member_id])
                ->post(route('member.packages.purchase', $package), [
                    'funding_source' => 'wallet',
                    'funding_wallet' => 'wallet',
                    'wallet_idempotency_key' => $key,
                ])
                ->assertRedirect()
                ->assertSessionDoesntHaveErrors();

            $purchase = PackagePurchase::query()
                ->where('package_code', $code)
                ->where('member_id', $member->member_id)
                ->firstOrFail();

            $this->assertSame(PackagePurchase::PENDING, $purchase->status);
            $this->assertSame($chart['price'], (string) $purchase->price_usd);
            $this->assertSame($chart['price'], (string) $purchase->walletReservation->reserved_amount);
            $this->assertSame('0.1000', $funds->totalAvailable($member->fresh()));

            $this->withSession(['member_context_id' => $member->member_id])
                ->post(route('member.packages.purchase', $package), [
                    'funding_source' => 'wallet',
                    'funding_wallet' => 'wallet',
                    'wallet_idempotency_key' => $key,
                ])
                ->assertRedirect();
            $this->assertSame(1, PackagePurchase::query()->where('member_id', $member->member_id)->count());

            $secondKey = (string) Str::uuid();
            $this->withSession(['member_context_id' => $member->member_id])
                ->post(route('member.packages.purchase', $package), [
                    'funding_source' => 'wallet',
                    'funding_wallet' => 'wallet',
                    'wallet_idempotency_key' => $secondKey,
                ])
                ->assertSessionHasErrors('wallet');

            $invoice = $service->approve($purchase, $admin);
            $replay = $service->approve($purchase->fresh(), $admin);
            $this->assertSame($invoice->id, $replay->id);
            $this->assertSame(PackagePurchaseReservation::SETTLED, $purchase->walletReservation->fresh()->status);
            $this->assertSame('0.1000', (string) $member->fresh()->working_wallet_amount);
            $this->assertSame(
                1,
                WalletLedgerEntry::query()
                    ->where('package_purchase_id', $purchase->id)
                    ->where('direction', WalletLedgerDirection::DEBIT)
                    ->count()
            );
        }

        $this->assertSame(7, PackagePurchase::query()->where('status', PackagePurchase::APPROVED)->count());
    }

    public function test_rejection_releases_reservation_and_intentional_second_purchase_is_allowed(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $member = $this->member('25.0000');
        $package = $this->seedPackage('DST-RY-007', 'Delta Share $10', '10.0000');
        $service = app(PackagePurchaseService::class);

        $first = $service->submitWallet($member, $package, (string) Str::uuid());
        $service->reject($first, $admin, 'Documents incomplete.');
        $this->assertSame(PackagePurchaseReservation::RELEASED, $first->walletReservation->fresh()->status);
        $this->assertSame('25.0000', app(PackagePurchaseFunds::class)->totalAvailable($member->fresh()));

        $second = $service->submitWallet($member->fresh(), $package, (string) Str::uuid());
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(PackagePurchase::PENDING, $second->status);
        $this->assertSame('15.0000', app(PackagePurchaseFunds::class)->totalAvailable($member->fresh()));
    }

    public function test_bare_numeric_payment_instructions_cannot_enable_submissions(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $qr = UploadedFile::fake()->image('pay-qr.png');

        $this->actingAs($admin)->from(route('admin.payments.settings'))
            ->put(route('admin.payments.settings.update'), [
                'currency_label' => 'USDT',
                'network' => 'BEP20',
                'receiving_address' => 'delta-support-public-address',
                'instructions' => '50',
                'qr_image' => $qr,
                'is_enabled' => '1',
            ])
            ->assertSessionHasErrors('instructions');

        $this->assertFalse(PaymentSetting::current()->fresh()->is_enabled);
    }

    private function member(string $working, string $roi = '0.0000', ?string $memberId = null): Member
    {
        $suffix = (string) random_int(100000000, 999999999);

        return Member::query()->create([
            'member_id' => $memberId ?? ('STW'.strtoupper(Str::random(6))),
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Wallet Form Member',
            'mobile_no' => '9'.$suffix,
            'email' => strtolower('wf'.Str::random(8).'@example.test'),
            'status' => 'active',
            'roi_wallet_amount' => $roi,
            'working_wallet_amount' => $working,
            'activation_wallet_amount' => '0.0000',
        ]);
    }

    private function seedPackage(string $code, string $name, string $price): Package
    {
        return Package::query()->updateOrCreate(
            ['code' => $code],
            [
                'name' => $name,
                'package_type' => Package::TYPE_TOUR_ROI,
                'price_usd' => $price,
                'denomination' => 'USDT',
                'roi_eligible' => false,
                'level_commission_eligible' => true,
                'is_active' => true,
                'sort_order' => 1,
                'income_source' => Package::INCOME_SOURCE_LEGACY,
            ]
        );
    }

    private function seedBrokenPaymentInstructions(): void
    {
        Storage::fake('local');
        $path = Storage::disk('local')->putFile('payment-qr', UploadedFile::fake()->image('broken-pay.png'));
        PaymentSetting::current()->forceFill([
            'currency_label' => 'USDT',
            'network' => 'BEP20',
            'receiving_address' => 'delta-support-public-address',
            'instructions' => '50',
            'qr_image_path' => $path,
            'is_enabled' => true,
        ])->save();
    }

    private function enablePayments(): void
    {
        Storage::fake('local');
        $path = Storage::disk('local')->putFile('payment-qr', UploadedFile::fake()->image('ok-pay.png'));
        PaymentSetting::current()->forceFill([
            'currency_label' => 'USDT',
            'network' => 'BEP20',
            'receiving_address' => 'delta-support-public-address',
            'instructions' => PaymentSetting::USDT_INSTRUCTION,
            'qr_image_path' => $path,
            'is_enabled' => true,
        ])->save();
    }
}
