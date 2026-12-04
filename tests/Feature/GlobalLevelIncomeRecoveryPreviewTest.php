<?php

namespace Tests\Feature;

use App\Models\LevelCommissionTransaction;
use App\Models\Member;
use App\Models\MemberPaymentBlock;
use App\Models\Package;
use App\Models\PackageIncomeTerm;
use App\Models\PackageLevelAccrual;
use App\Models\PackageLevelIncomeEntitlementCorrection;
use App\Models\PackagePlanVersion;
use App\Models\PackagePurchase;
use App\Models\PackagePurchasePackageIdCorrection;
use App\Models\WalletLedgerEntry;
use App\Support\SevenPackageLevelIncome;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class GlobalLevelIncomeRecoveryPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-04 12:00:00', 'Asia/Kolkata'));
        config([
            'deltasupport.package_income.timezone' => 'Asia/Kolkata',
            'deltasupport.package_income.schedule_time' => '00:10',
            'deltasupport.package_income.wait_days' => 10,
            'deltasupport.member_payment_controls.financial_integration_authorized' => false,
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_preview_covers_all_seven_packages_and_preserves_historical_premium_1000_pool(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC001', 'ST666666', '2026-09-01 00:00:00');
        $this->approvePurchase($recipient, $packages['DST-ROI-002'], '2026-09-01 10:00:00', '0.2400', 400);

        $sourcePurchases = [];
        foreach (SevenPackageLevelIncome::packages() as $code => $chart) {
            $source = $this->member('STSRC'.str_pad((string) count($sourcePurchases), 4, '0', STR_PAD_LEFT), 'STREC001', '2026-09-01 00:00:00');
            $sourcePurchases[$code] = $this->approvePurchase(
                $source,
                $packages[$code],
                '2026-10-01 10:00:00',
                $chart['commission_pool'],
                $chart['commission_days'],
                10,
                $chart['price']
            );
        }

        $premium = $this->member('STSRC1000', 'STREC001', '2026-09-01 00:00:00');
        $premiumThousand = $this->approvePurchase(
            $premium,
            $packages['DST-TOUR-003'],
            '2026-10-01 10:00:00',
            '2.4000',
            400,
            10,
            '1000.0000',
            'PREMIUM $1000'
        );
        $misclassifiedPremium = $this->member('STSRC1001', 'STREC001', '2026-09-01 00:00:00');
        $misclassifiedPremiumPurchase = $this->approvePurchase(
            $misclassifiedPremium,
            $packages['DST-TOUR-003'],
            '2026-10-01 10:00:00',
            '1.2000',
            400,
            10,
            '1000.0000',
            'PREMIUM $1000'
        );

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $lines = collect($report['recovery_lines']);

        foreach ($sourcePurchases as $code => $purchase) {
            $line = $lines->firstWhere('source_purchase_id', (int) $purchase->id);
            $this->assertNotNull($line, 'Missing line for '.$code.'; blocked='.json_encode($report['blocked_records']).'; purchases='.json_encode($report['purchases']));
            $this->assertSame('2026-10-11', $line['business_date']);
            $this->assertSame('STREC001', $line['recipient_member_id']);
            $this->assertSame('originally_authorized', $line['entitlement_class']);
            $expected = $code === SevenPackageLevelIncome::SHARE_10_CODE
                ? SevenPackageLevelIncome::share10DailyAllocationForDay(0)[1]
                : bcdiv(bcmul(SevenPackageLevelIncome::packages()[$code]['commission_pool'], '25.0000', 4), '100', 4);
            $this->assertSame(bcadd($expected, '0', 4), $line['expected_commission']);
        }

        $premiumRow = collect($report['purchases'])->firstWhere('source_purchase_id', (int) $premiumThousand->id);
        $this->assertSame('historical-premium-1000', $premiumRow['package_identity']);
        $this->assertSame('2.4000', $premiumRow['original_pool']);
        $this->assertSame(400, $premiumRow['original_days']);
        $this->assertSame(
            '0.6000',
            collect($report['recovery_lines'])
                ->firstWhere('source_purchase_id', (int) $premiumThousand->id)['expected_commission']
        );
        $misclassifiedPremiumRow = collect($report['purchases'])
            ->firstWhere('source_purchase_id', (int) $misclassifiedPremiumPurchase->id);
        $this->assertSame('2.4000', $misclassifiedPremiumRow['original_pool']);
        $this->assertSame(400, $misclassifiedPremiumRow['original_days']);
        $this->assertNotEmpty($misclassifiedPremiumRow['entitlement_warning']);
        $this->assertSame('0.6000', collect($report['recovery_lines'])
            ->firstWhere('source_purchase_id', (int) $misclassifiedPremiumPurchase->id)['expected_commission']);
        $this->assertFalse($report['mutates']);
        $this->assertSame(0, WalletLedgerEntry::query()->count());
        $this->assertSame(0, PackageLevelAccrual::query()->count());
    }

    public function test_premium_entitlements_reconcile_normal_and_prem_reference_formats(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC010', 'ST666666', '2026-09-01 00:00:00');
        $this->approvePurchase($recipient, $packages['DST-ROI-002'], '2026-09-01 10:00:00', '0.2400', 400);
        $misidentifiedPlan = PackagePlanVersion::query()->create([
            'package_id' => $packages['DST-TOUR-003']->id,
            'version_number' => 1,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'commission_pool' => '1.2000',
            'commission_days' => 400,
            'level_commission_eligible' => true,
            'wait_days' => 10,
        ]);

        $cases = [];
        foreach ([
            ['STPREM001', '2.4000', 400, 'PLVL', null],
            ['STPREM002', null, null, 'PLVL-PREM', $misidentifiedPlan],
        ] as [$memberId, $pool, $days, $prefix, $planVersion]) {
            $source = $this->member($memberId, $recipient->member_id, '2026-09-01 00:00:00');
            $purchase = $this->approvePurchase(
                $source,
                $packages['DST-TOUR-003'],
                '2026-10-01 10:00:00',
                $pool,
                $days,
                10,
                '1000.0000',
                'PREMIUM $1000',
                $planVersion
            );
            $businessDate = '2026-10-11';
            $datePart = $prefix === 'PLVL' ? $businessDate : '20261011';
            $reference = $prefix.'-'.$purchase->id.'-'.$recipient->member_id.'-'.$datePart;

            PackageLevelAccrual::query()->create([
                'reference' => $reference,
                'idempotency_key' => (string) Str::uuid(),
                'package_purchase_id' => $purchase->id,
                'member_id' => $recipient->member_id,
                'member_name' => $recipient->member_name,
                'from_member_id' => $source->member_id,
                'from_member_name' => $source->member_name,
                'level' => 1,
                'package_code' => 'DST-TOUR-003',
                'package_name' => 'PREMIUM $1000',
                'business_date' => $businessDate,
                'pool_amount' => '2.4000',
                'rate_percentage' => '25.0000',
                'amount' => '0.6000',
                'status' => 'accrued',
            ]);
            WalletLedgerEntry::query()->create([
                'wallet' => 'working',
                'direction' => 'credit',
                'amount' => '0.6000',
                'opening_balance' => '0.0000',
                'closing_balance' => '0.6000',
                'denomination' => 'USDT',
                'member_id' => $recipient->member_id,
                'reference' => $reference,
                'idempotency_key' => (string) Str::uuid(),
                'package_purchase_id' => $purchase->id,
                'actor' => 'fixture',
                'reason' => 'premium reference format fixture',
            ]);
            $cases[] = $purchase;
        }

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        foreach ($cases as $purchase) {
            $purchaseRow = collect($report['purchases'])->firstWhere('source_purchase_id', (int) $purchase->id);
            $line = collect($report['recovery_lines'])->firstWhere('source_purchase_id', (int) $purchase->id);
            $this->assertSame('historical-premium-1000', $purchaseRow['package_identity']);
            $this->assertSame('originally_authorized', $line['entitlement_class']);
            $this->assertSame('verified_historical_premium_identity', $purchaseRow['original_entitlement_resolution']);
            $this->assertSame('2.4000', $purchaseRow['original_pool']);
            $this->assertSame(400, $purchaseRow['original_days']);
            $this->assertSame('0.6000', $line['already_credited']);
            $this->assertSame('0.0000', $line['unpaid_difference']);
            $this->assertSame('matched', $line['credit_reconciliation']);
        }

        $this->assertSame('1.2000', $report['existing_credit_reconciliation']['matched']['verified_matched_credit_amount']);
        $this->assertSame('1.2000', $report['existing_credit_reconciliation']['matched']['package_accrual_amount']);
        $this->assertSame('1.2000', $report['existing_credit_reconciliation']['matched']['wallet_ledger_credit_amount']);
        $this->assertSame(0, $report['existing_credit_reconciliation']['unmatched']['line_count']);
        $this->assertSame(0, $report['existing_credit_reconciliation']['ambiguous']['line_count']);
        $this->assertSame(0, $report['existing_credit_reconciliation']['duplicate']['line_count']);
        $this->assertSame(0, $report['source_counts']['orphaned_wallet_ledger_rows']);
    }

    public function test_verified_package_identity_correction_resolves_historical_premium_without_purchase_id_allowlist(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC020', 'ST666666', '2026-09-01 00:00:00');
        $this->approvePurchase($recipient, $packages['DST-ROI-002'], '2026-09-01 10:00:00', '0.2400', 400);
        $source = $this->member('STPREM020', $recipient->member_id, '2026-09-01 00:00:00');
        $purchase = $this->approvePurchase(
            $source,
            $packages['DST-TOUR-003'],
            '2026-10-01 10:00:00',
            '2.4000',
            400,
            10,
            '1000.0000',
            'Premium $1,000'
        );

        PackagePurchasePackageIdCorrection::query()->create([
            'package_purchase_id' => $purchase->id,
            'member_id' => $purchase->member_id,
            'package_code' => $purchase->package_code,
            'from_package_id' => $packages['DST-TOUR-004']->id,
            'from_package_code' => 'DST-TOUR-004',
            'to_package_id' => $packages['DST-TOUR-003']->id,
            'to_package_code' => 'DST-TOUR-003',
            'purchase_type_preserved' => $purchase->package_type,
            'idempotency_key' => 'identity-correction-fixture-'.$purchase->id,
            'actor' => 'fixture',
            'reason' => 'verified historical package identity fixture',
            'dependency_snapshot' => [
                'reference' => $purchase->reference,
                'member_id' => $purchase->member_id,
                'status' => PackagePurchase::APPROVED,
                'package_code' => 'DST-TOUR-003',
                'package_type' => $purchase->package_type,
                'package_id' => $packages['DST-TOUR-004']->id,
                'joined_code' => 'DST-TOUR-004',
                'price_usd' => '1000.0000',
            ],
        ]);

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $purchaseRow = collect($report['purchases'])->firstWhere('source_purchase_id', (int) $purchase->id);
        $line = collect($report['recovery_lines'])->firstWhere('source_purchase_id', (int) $purchase->id);

        $this->assertSame('historical-premium-1000', $purchaseRow['package_identity']);
        $this->assertSame('package_identity_correction_audit', $purchaseRow['identity_evidence']['source']);
        $this->assertSame('2.4000', $purchaseRow['original_pool']);
        $this->assertSame(400, $purchaseRow['original_days']);
        $this->assertSame('originally_authorized', $line['entitlement_class']);
        $this->assertSame('0.6000', $line['expected_commission']);
    }

    public function test_matched_credits_outside_eligible_lines_are_explained_and_not_suppressed(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC021', 'ST666666', '2026-09-01 00:00:00');
        $source = $this->member('STSRC021', $recipient->member_id, '2026-09-01 00:00:00');
        $purchase = $this->approvePurchase(
            $source,
            $packages['DST-TOUR-001'],
            '2026-10-01 10:00:00',
            '0.1200',
            400
        );
        $reference = 'PLVL-'.$purchase->id.'-'.$recipient->member_id.'-20261011';
        PackageLevelAccrual::query()->create([
            'reference' => $reference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'member_id' => $recipient->member_id,
            'member_name' => $recipient->member_name,
            'from_member_id' => $source->member_id,
            'from_member_name' => $source->member_name,
            'level' => 1,
            'package_code' => 'DST-TOUR-001',
            'package_name' => 'SILVER',
            'business_date' => '2026-10-11',
            'pool_amount' => '0.1200',
            'rate_percentage' => '25.0000',
            'amount' => '0.0300',
            'status' => 'accrued',
        ]);
        WalletLedgerEntry::query()->create([
            'wallet' => 'working',
            'direction' => 'credit',
            'amount' => '0.0300',
            'opening_balance' => '0.0000',
            'closing_balance' => '0.0300',
            'denomination' => 'USDT',
            'member_id' => $recipient->member_id,
            'reference' => $reference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'actor' => 'fixture',
            'reason' => 'historically ineligible credit fixture',
        ]);

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $blocked = collect($report['blocked_records'])->firstWhere('source_purchase_id', (int) $purchase->id);
        $category = $report['excluded_credit_reconciliation']['by_reason']['personal_activation_mismatch'];

        $this->assertSame('matched', $blocked['credit_reconciliation']);
        $this->assertSame('personal_activation_mismatch', $blocked['exclusion_category']);
        $this->assertSame('0.0300', $report['existing_credit_reconciliation']['matched']['verified_matched_credit_amount']);
        $this->assertSame('0.0000', $report['excluded_credit_reconciliation']['eligible_line_matched_amount']);
        $this->assertSame('0.0300', $report['excluded_credit_reconciliation']['matched_credit_outside_eligible_lines_amount']);
        $this->assertSame('0.0300', $category['wallet_ledger_credit_amount']);
    }

    public function test_linked_new_package_plan_entitlement_is_original_not_retroactive(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC022', 'ST666666', '2026-09-01 00:00:00');
        $this->approvePurchase($recipient, $packages['DST-ROI-002'], '2026-09-01 10:00:00', '0.2400', 400);
        $plan = PackagePlanVersion::query()->create([
            'package_id' => $packages['DST-RY-007']->id,
            'version_number' => 99,
            'status' => PackagePlanVersion::STATUS_PUBLISHED,
            'commission_pool' => '0.0250',
            'commission_days' => 400,
            'level_commission_eligible' => true,
            'wait_days' => 10,
        ]);
        $source = $this->member('STSRC022', $recipient->member_id, '2026-09-01 00:00:00');
        $purchase = $this->approvePurchase(
            $source,
            $packages['DST-RY-007'],
            '2026-10-01 10:00:00',
            null,
            null,
            10,
            '10.0000',
            'Delta Share $10',
            $plan
        );

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $purchaseRow = collect($report['purchases'])->firstWhere('source_purchase_id', (int) $purchase->id);
        $line = collect($report['recovery_lines'])->firstWhere('source_purchase_id', (int) $purchase->id);

        $this->assertSame('original', $purchaseRow['original_entitlement']);
        $this->assertSame('originally_authorized', $line['entitlement_class']);
        $this->assertSame('matches_current_chart', $purchaseRow['original_vs_chart']);
        $this->assertSame('25.0000', $line['commission_rate_percentage']);
        $this->assertSame('legacy', $line['commission_rule_mode']);
    }

    public function test_waiting_period_historical_activation_and_payment_control_are_evaluated_per_business_date(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC002', 'ST666666', '2026-09-01 00:00:00');
        $source = $this->member('STSRC2001', 'STREC002', '2026-09-01 00:00:00');
        $sourcePurchase = $this->approvePurchase(
            $source,
            $packages['DST-TOUR-001'],
            '2026-10-01 10:00:00',
            '0.1200',
            400
        );

        $beforeWait = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-10');
        $this->assertSame([], $beforeWait['recovery_lines']);

        $activation = $this->approvePurchase(
            $recipient,
            $packages['DST-ROI-002'],
            '2026-10-12 00:00:00',
            '0.2400',
            400
        );
        MemberPaymentBlock::query()->create([
            'member_id' => $recipient->member_id,
            'income_type' => MemberPaymentBlock::TYPE_LEVEL,
            'start_date' => '2026-10-12',
            'end_date' => '2026-10-13',
        ]);
        WalletLedgerEntry::query()->create([
            'wallet' => 'working',
            'direction' => 'credit',
            'amount' => '0.0300',
            'opening_balance' => '0.0000',
            'closing_balance' => '0.0300',
            'denomination' => 'USDT',
            'member_id' => $recipient->member_id,
            'reference' => 'PLVL-'.$sourcePurchase->id.'-'.$recipient->member_id.'-20261012',
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $sourcePurchase->id,
            'actor' => 'fixture',
            'reason' => 'ineligible-credit fixture',
        ]);
        config(['deltasupport.member_payment_controls.financial_integration_authorized' => true]);

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-13');
        $dates = collect($report['recovery_lines'])
            ->where('source_purchase_id', (int) $sourcePurchase->id)
            ->pluck('business_date')
            ->unique()
            ->values()
            ->all();

        $this->assertSame(['2026-10-13'], $dates, json_encode($report['blocked_records']));
        $this->assertTrue(collect($report['blocked_records'])->contains(
            fn (array $row): bool => ($row['source_purchase_id'] ?? null) === (int) $sourcePurchase->id
                && ($row['business_date'] ?? null) === '2026-10-12'
                && str_contains((string) ($row['reason'] ?? ''), 'historically ineligible')
        ));
        $this->assertNotNull($activation->id);
        $this->assertSame('2026-10-11', collect($report['purchases'])
            ->firstWhere('source_purchase_id', (int) $sourcePurchase->id)['original_first_accrual_date']);
    }

    public function test_partial_wallet_credit_is_subtracted_once_and_mismatched_wallet_reconciliation_is_blocked(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC003', 'ST666666', '2026-09-01 00:00:00');
        $this->approvePurchase($recipient, $packages['DST-ROI-002'], '2026-09-01 10:00:00', '0.2400', 400);
        $source = $this->member('STSRC3001', 'STREC003', '2026-09-01 00:00:00');
        $purchase = $this->approvePurchase($source, $packages['DST-TOUR-001'], '2026-10-01 10:00:00', '0.1200', 400);
        $reference = 'PLVL-'.$purchase->id.'-'.$recipient->member_id.'-20261011';

        PackageLevelAccrual::query()->create([
            'reference' => $reference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'member_id' => $recipient->member_id,
            'member_name' => $recipient->member_name,
            'from_member_id' => $source->member_id,
            'from_member_name' => $source->member_name,
            'level' => 1,
            'package_code' => 'DST-TOUR-001',
            'package_name' => 'SILVER',
            'business_date' => '2026-10-11',
            'pool_amount' => '0.1200',
            'rate_percentage' => '25.0000',
            'amount' => '0.0100',
            'status' => 'accrued',
        ]);
        WalletLedgerEntry::query()->create([
            'wallet' => 'working',
            'direction' => 'credit',
            'amount' => '0.0100',
            'opening_balance' => '0.0000',
            'closing_balance' => '0.0100',
            'denomination' => 'USDT',
            'member_id' => $recipient->member_id,
            'reference' => $reference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'actor' => 'fixture',
            'reason' => 'fixture',
        ]);

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $line = collect($report['recovery_lines'])->firstWhere('source_purchase_id', (int) $purchase->id);
        $this->assertNotNull($line, json_encode($report['blocked_records']));
        $this->assertSame('0.0100', $line['already_credited']);
        $this->assertSame('0.0200', $line['unpaid_difference']);
        $this->assertSame('unpaid_preview', $line['recovery_status']);
        $this->assertSame(1, count(array_filter(
            $report['recovery_lines'],
            fn (array $candidate): bool => $candidate['source_purchase_id'] === (int) $purchase->id
                && $candidate['recipient_member_id'] === $recipient->member_id
        )));

        DB::table('wallet_ledger_entries')
            ->where('reference', $reference)
            ->update(['amount' => '0.0200']);
        $mismatch = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $mismatchedLine = collect($mismatch['recovery_lines'])->firstWhere('source_purchase_id', (int) $purchase->id);
        $this->assertSame('blocked_for_reconciliation', $mismatchedLine['recovery_status']);
        $this->assertSame('unmatched', $mismatchedLine['credit_reconciliation']);
        $this->assertSame('0.0000', $mismatchedLine['unpaid_difference']);

        $unmatchedReference = 'PLVL-'.$purchase->id.'-'.$recipient->member_id.'-20261012';
        WalletLedgerEntry::query()->create([
            'wallet' => 'working',
            'direction' => 'credit',
            'amount' => '0.0300',
            'opening_balance' => '0.0100',
            'closing_balance' => '0.0400',
            'denomination' => 'USDT',
            'member_id' => $recipient->member_id,
            'reference' => $unmatchedReference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'actor' => 'fixture',
            'reason' => 'ledger without accrual fixture',
        ]);
        $historicalAsOf = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $this->assertSame('0.0200', $historicalAsOf['existing_credits']['working_wallet_ledger_credit_amount']);
        $missingAccrual = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-12');
        $missingAccrualLine = collect($missingAccrual['recovery_lines'])
            ->first(fn (array $candidate): bool => $candidate['source_purchase_id'] === (int) $purchase->id
                && $candidate['business_date'] === '2026-10-12');
        $this->assertSame('blocked_for_reconciliation', $missingAccrualLine['recovery_status']);
        $this->assertSame('0.0000', $missingAccrualLine['unpaid_difference']);

        $duplicateReference = 'PLVL-'.$purchase->id.'-'.$recipient->member_id.'-20261013';
        PackageLevelAccrual::query()->create([
            'reference' => $duplicateReference,
            'idempotency_key' => (string) Str::uuid(),
            'package_purchase_id' => $purchase->id,
            'member_id' => $recipient->member_id,
            'member_name' => $recipient->member_name,
            'from_member_id' => $source->member_id,
            'from_member_name' => $source->member_name,
            'level' => 1,
            'package_code' => 'DST-TOUR-001',
            'package_name' => 'SILVER',
            'business_date' => '2026-10-13',
            'pool_amount' => '0.1200',
            'rate_percentage' => '25.0000',
            'amount' => '0.0300',
            'status' => 'accrued',
        ]);
        foreach ([
            $duplicateReference,
            'PLVL-PREM-'.$purchase->id.'-'.$recipient->member_id.'-20261013',
        ] as $referenceForDuplicate) {
            WalletLedgerEntry::query()->create([
                'wallet' => 'working',
                'direction' => 'credit',
                'amount' => '0.0150',
                'opening_balance' => '0.0100',
                'closing_balance' => '0.0250',
                'denomination' => 'USDT',
                'member_id' => $recipient->member_id,
                'reference' => $referenceForDuplicate,
                'idempotency_key' => (string) Str::uuid(),
                'package_purchase_id' => $purchase->id,
                'actor' => 'fixture',
                'reason' => 'duplicate reference variant fixture',
            ]);
        }
        $duplicateReport = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-13');
        $duplicateLine = collect($duplicateReport['recovery_lines'])
            ->first(fn (array $candidate): bool => $candidate['source_purchase_id'] === (int) $purchase->id
                && $candidate['business_date'] === '2026-10-13');
        $this->assertSame('blocked_for_reconciliation', $duplicateLine['recovery_status']);
        $this->assertSame('duplicate', $duplicateLine['credit_reconciliation']);
        $this->assertSame('0.0000', $duplicateLine['unpaid_difference']);

        LevelCommissionTransaction::query()->create([
            'reference' => 'LEGACY-'.Str::uuid(),
            'investment_id' => 'INV-LEGACY-'.Str::uuid(),
            'member_id' => $recipient->member_id,
            'member_name' => $recipient->member_name,
            'from_member_id' => $source->member_id,
            'from_member_name' => $source->member_name,
            'level' => 1,
            'business_date' => '2026-10-11',
            'on_amount' => '0.1200',
            'rate_percentage' => '25.000',
            'income_amount' => '0.0300',
        ]);
        $legacyAmbiguity = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $ambiguousLine = collect($legacyAmbiguity['recovery_lines'])->firstWhere('source_purchase_id', (int) $purchase->id);
        $this->assertSame('blocked_for_reconciliation', $ambiguousLine['recovery_status']);
        $this->assertSame('0.0000', $ambiguousLine['unpaid_difference']);
        $this->assertSame('0.0300', $ambiguousLine['legacy_transaction_amount']);
    }

    public function test_missing_entitlement_is_separated_from_existing_correction_and_uses_approval_based_start(): void
    {
        $packages = $this->seedChartPackages();
        $this->member('ST666666', 'ST666666', '2026-09-01 00:00:00');
        $recipient = $this->member('STREC004', 'ST666666', '2026-09-01 00:00:00');
        $this->approvePurchase($recipient, $packages['DST-ROI-002'], '2026-09-01 10:00:00', '0.2400', 400);

        $retroSource = $this->member('STSRC4001', 'STREC004', '2026-09-01 00:00:00');
        $retroPurchase = $this->approvePurchase(
            $retroSource,
            $packages['DST-RY-006'],
            '2026-10-01 10:00:00',
            null,
            null,
            10
        );
        $correctedSource = $this->member('STSRC4002', 'STREC004', '2026-09-01 00:00:00');
        $correctedPurchase = $this->approvePurchase(
            $correctedSource,
            $packages['DST-TOUR-001'],
            '2026-10-01 10:00:00',
            null,
            null,
            10
        );
        $partialSource = $this->member('STSRC4003', 'STREC004', '2026-09-01 00:00:00');
        $partialPurchase = $this->approvePurchase(
            $partialSource,
            $packages['DST-TOUR-001'],
            '2026-10-01 10:00:00',
            '0.1200',
            null,
            10
        );
        PackageLevelIncomeEntitlementCorrection::query()->create([
            'package_purchase_id' => $correctedPurchase->id,
            'member_id' => $correctedSource->member_id,
            'package_code' => $correctedPurchase->package_code,
            'commission_pool' => '0.1200',
            'commission_days' => 400,
            'idempotency_key' => (string) Str::uuid(),
            'actor' => 'fixture',
            'reason' => 'isolated correction fixture',
        ]);

        $beforeWait = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-10');
        $this->assertSame([], $beforeWait['recovery_lines']);

        $report = app(\App\Services\GlobalLevelIncomeRecoveryPreview::class)->preview('2026-10-11');
        $retroLine = collect($report['recovery_lines'])->firstWhere('source_purchase_id', (int) $retroPurchase->id);
        $correctedLine = collect($report['recovery_lines'])->firstWhere('source_purchase_id', (int) $correctedPurchase->id);
        $partialRow = collect($report['purchases'])->firstWhere('source_purchase_id', (int) $partialPurchase->id);
        $this->assertSame('retroactive_policy', $retroLine['entitlement_class']);
        $this->assertSame('2026-10-11', $retroLine['business_date']);
        $this->assertSame('2026-10-11', collect($report['purchases'])
            ->firstWhere('source_purchase_id', (int) $retroPurchase->id)['proposed_retroactive_first_accrual_date']);
        $this->assertSame('originally_authorized', $correctedLine['entitlement_class']);
        $this->assertSame('blocked', $partialRow['original_entitlement']);
        $this->assertSame([], collect($report['recovery_lines'])
            ->where('source_purchase_id', (int) $partialPurchase->id)
            ->all());
        $this->assertSame(1, $report['source_counts']['purchases_with_existing_corrections']);
        $this->assertSame('0.0300', $retroLine['expected_commission']);
    }

    public function test_artisan_json_preview_is_read_only_and_reports_explicit_purchase_slots(): void
    {
        $this->seedChartPackages();
        $before = [
            'members' => Member::query()->count(),
            'purchases' => PackagePurchase::query()->count(),
            'accruals' => PackageLevelAccrual::query()->count(),
            'ledger' => WalletLedgerEntry::query()->count(),
            'legacy' => LevelCommissionTransaction::query()->count(),
        ];

        $exit = Artisan::call('financial:preview-global-level-income-recovery', [
            '--as-of' => '2026-12-04',
            '--json' => true,
        ]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertFalse($report['mutates']);
        foreach ([42, 47, 48, 49, 50, 51, 73] as $purchaseId) {
            $this->assertArrayHasKey($purchaseId, $report['explicit_purchases']);
        }
        $this->assertSame($before, [
            'members' => Member::query()->count(),
            'purchases' => PackagePurchase::query()->count(),
            'accruals' => PackageLevelAccrual::query()->count(),
            'ledger' => WalletLedgerEntry::query()->count(),
            'legacy' => LevelCommissionTransaction::query()->count(),
        ]);
    }

    /**
     * @return array<string, Package>
     */
    private function seedChartPackages(): array
    {
        $packages = [];
        foreach (SevenPackageLevelIncome::packages() as $code => $chart) {
            $packages[$code] = Package::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => strtoupper($chart['name']),
                    'price_usd' => $chart['price'],
                    'denomination' => 'USDT',
                    'package_type' => Package::TYPE_TOUR_ROI,
                    'roi_eligible' => true,
                    'auto_roi_enabled' => true,
                    'level_commission_eligible' => true,
                    'is_active' => true,
                    'income_source' => Package::INCOME_SOURCE_LEGACY,
                    'sort_order' => count($packages) + 1,
                ]
            );
        }

        return $packages;
    }

    private function member(string $memberId, ?string $sponsorId, string $createdAt): Member
    {
        $member = Member::query()->create([
            'member_id' => $memberId,
            'sponsor_id' => $sponsorId,
            'sponsor_name' => $sponsorId,
            'member_name' => 'Member '.$memberId,
            'mobile_no' => substr(str_pad((string) hexdec(substr(sha1($memberId), 0, 8)), 10, '0', STR_PAD_LEFT), -10),
            'email' => strtolower($memberId).'@global-recovery.test',
            'status' => 'active',
            'password' => bcrypt('password'),
            'roi_wallet_amount' => '0.0000',
            'working_wallet_amount' => '0.0000',
            'activation_wallet_amount' => '0.0000',
        ]);
        DB::table('members')
            ->where('member_id', $memberId)
            ->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);

        return $member->fresh();
    }

    private function approvePurchase(
        Member $member,
        Package $package,
        string $approvedAt,
        ?string $pool,
        ?int $days,
        ?int $waitDays = 10,
        ?string $purchasePrice = null,
        ?string $purchaseName = null,
        ?PackagePlanVersion $planVersion = null
    ): PackagePurchase {
        $purchase = PackagePurchase::query()->create([
            'reference' => 'PUR-'.Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'member_id' => $member->member_id,
            'package_id' => $package->id,
            'package_plan_version_id' => $planVersion?->id,
            'package_code' => $package->code,
            'package_name' => $purchaseName ?? $package->name,
            'package_type' => $package->package_type,
            'price_usd' => $purchasePrice ?? $package->price_usd,
            'denomination' => 'USDT',
            'network' => 'TRC20',
            'payment_reference' => 'TX-'.Str::uuid(),
            'status' => PackagePurchase::APPROVED,
            'submitted_at' => $approvedAt,
            'reviewed_at' => $approvedAt,
            'funding_source' => PackagePurchase::FUNDING_EXTERNAL,
            'created_at' => $approvedAt,
            'updated_at' => $approvedAt,
        ]);

        PackageIncomeTerm::query()->create([
            'package_purchase_id' => $purchase->id,
            'package_plan_version_id' => $planVersion?->id,
            'reference' => 'PIT-'.Str::uuid(),
            'income_eligible' => true,
            'monthly_amount' => '0.0000',
            'duration_months' => 1,
            'commission_base' => $pool,
            'commission_days' => $days,
            'wait_days' => $waitDays,
            'first_accrual_date' => CarbonImmutable::parse($approvedAt, 'Asia/Kolkata')
                ->addDays((int) $waitDays)
                ->toDateString(),
            'snapshotted_at' => $approvedAt,
        ]);

        return $purchase->fresh();
    }
}
