<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Models\Investment;
use App\Models\InvestmentWithdrawal;
use App\Models\LevelCommissionTransaction;
use App\Models\PackageLevelAccrual;
use App\Models\PackageRoiAccrual;
use App\Models\RoiTransaction;
use App\Services\MailDeliveryNotice;
use App\Services\MemberPasswordSetupMailer;
use App\Services\MemberRegistrationService;
use App\Services\RankService;
use App\Services\MemberEmailAccountPolicy;
use App\Services\MemberPhoneAccountPolicy;
use App\Services\Rewards\TeamBusinessCalculationService;
use App\Services\MemberFundSummary;
use App\Models\WalletLedgerEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MemberController extends Controller
{
    protected function formatMembers($members): array
    {
        return $members
            ->map(function (Member $member, $index) {
                $packageDisplay = $member->packageDirectoryDisplay();

                return [
                    'serial' => $index + 1,
                    'id' => $member->id,
                    'member_id' => $member->member_id,
                    'name' => $member->member_name,
                    'joining_date' => $member->created_at ? $member->created_at->format('d-M-Y') : 'N/A',
                    'sponsor_id' => $member->sponsor_id,
                    'sponsor_name' => $member->sponsor_name,
                    'email' => $member->email,
                    'mobile' => $member->mobile_no,
                    'investment_amount' => (float) ($member->investment_amount ?? 0),
                    'status' => $member->status,
                    'account_status' => $member->status === 'active' ? 'Active' : 'Inactive',
                    'package_status' => $packageDisplay['badge'],
                    'package_tone' => $packageDisplay['tone'],
                    'package_lines' => $packageDisplay['lines'],
                ];
            })
            ->values()
            ->all();
    }

    protected function generateMemberId(): string
    {
        for ($counter = 100000; $counter <= 999999; $counter++) {
            $candidate = 'ST' . $counter;
            if ($candidate === MemberRegistrationService::ADMIN_SPONSOR_ID) {
                continue;
            }

            if (! Member::where('member_id', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw new \RuntimeException('No available Member ID found.');
    }

    protected function normalizePhone(string $phone): string
    {
        return app(MemberPhoneAccountPolicy::class)->normalize($phone);
    }

    protected function normalizeMemberName(string $memberName): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim((string) $memberName));

        return $normalized ?? '';
    }

    protected function resolveSponsorId(): string
    {
        $user = auth()->user();

        if (! $user) {
            return 'ST666666';
        }

        if (strtolower($user->email) === 'admin@gmail.com') {
            return 'ST666666';
        }

        $member = Member::where('email', $user->email)->first();

        return $member?->member_id ?? 'ST666666';
    }

    protected function resolveSponsorName(string $sponsorId): string
    {
        if ($sponsorId === 'ST666666') {
            return 'Admin';
        }

        $member = Member::where('member_id', $sponsorId)->first();

        return $member?->member_name ?? 'Admin';
    }

    protected function resolveSponsorDetails(Request $request): array
    {
        $requestedSponsorId = trim((string) $request->input('sponsor_id', ''));

        if ($requestedSponsorId === '') {
            $sponsorId = $this->resolveSponsorId();

            return [
                'sponsor_id' => $sponsorId,
                'sponsor_name' => $this->resolveSponsorName($sponsorId),
            ];
        }

        if (strtoupper($requestedSponsorId) === 'ST666666') {
            return [
                'sponsor_id' => 'ST666666',
                'sponsor_name' => 'Admin',
            ];
        }

        $member = Member::where('member_id', $requestedSponsorId)->first();

        if (! $member) {
            // Reject arbitrary/non-existing Sponsor IDs instead of silently defaulting to Admin.
            throw ValidationException::withMessages([
                'sponsor_id' => 'Invalid Sponsor ID. Enter an existing Member ID or leave it blank to use the default sponsor.',
            ]);
        }

        return [
            'sponsor_id' => $member->member_id,
            'sponsor_name' => $member->member_name,
        ];
    }

    public function active()
    {
        return $this->memberList(request(), 'active', 'admin.members.active-member');
    }

    public function inactive()
    {
        return $this->memberList(request(), 'inactive', 'admin.members.inactive');
    }

    public function searchMembers(Request $request)
    {
        $member = Member::where('member_id', \App\Support\MemberContext::id($request))->firstOrFail();
        $term = trim((string) $request->query('member_id', ''));

        if ($term === '') {
            return response()->json([]);
        }

        $authorizedIds = Member::authorizedMemberIds($member->member_id);

        $results = Member::query()
            ->whereIn('member_id', $authorizedIds)
            ->where(function ($query) use ($term) {
                $query->where('member_id', 'like', '%' . $term . '%')
                    ->orWhere('member_name', 'like', '%' . $term . '%');
            })
            ->select(['member_id', 'member_name', 'status'])
            ->orderBy('member_id')
            ->limit(10)
            ->get()
            ->map(fn (Member $item) => [
                'member_id' => $item->member_id,
                'member_name' => $item->member_name,
                'status' => $item->status,
            ])
            ->values()
            ->all();

        return response()->json($results);
    }

    public function lookupMember(Request $request)
    {
        $member = Member::where('member_id', \App\Support\MemberContext::id($request))->firstOrFail();
        $requestedMemberId = trim((string) $request->query('member_id', ''));

        if ($requestedMemberId === '') {
            return response()->json(['message' => 'Member ID is required.'], 422);
        }

        $authorizedIds = Member::authorizedMemberIds($member->member_id);
        $target = Member::query()
            ->whereIn('member_id', $authorizedIds)
            ->where('member_id', $requestedMemberId)
            ->first();

        if (! $target) {
            return response()->json(['message' => 'The selected member id is invalid.'], 404);
        }

        return response()->json([
            'member_id' => $target->member_id,
            'member_name' => $target->member_name,
            'status' => $target->status,
        ]);
    }

    public function memberPanel(string $memberId, Request $request)
    {
        $member = Member::where('member_id', $memberId)->firstOrFail();

        $totalInvestment = (float) Investment::where('member_id', $member->member_id)->sum('amount');
        $activeInvestment = (float) Investment::where('member_id', $member->member_id)
            ->where('status', 'active')
            ->sum('amount');
        $withdrawnAmount = (float) InvestmentWithdrawal::where('member_id', $member->member_id)
            ->sum('withdrawal_amount');
        $teamMemberIds = $this->descendantMemberIds($member->member_id);
        $teamActiveInvestment = (float) Investment::whereIn('member_id', $teamMemberIds)
            ->where('status', 'active')
            ->sum('amount');
        $teamInactiveInvestment = (float) Investment::whereIn('member_id', $teamMemberIds)
            ->where('status', 'active')
            ->whereHas('member', fn ($query) => $query->where('status', 'inactive'))
            ->sum('amount');
        $rankService = app(RankService::class);
        if (! $request->routeIs('admin.member-panel')) {
            $rankService->syncMemberRankAchievement($member);
            $member->refresh();
        }
        $rankData = $rankService->calculateForMember($member);
        $packageBusiness = app(TeamBusinessCalculationService::class)
            ->businessForMembers([$member->member_id])[$member->member_id];
        $fundSummary = app(MemberFundSummary::class)->forMember($member);
        $levelUnlock = app(\App\Services\ReferralLevelEligibility::class)->forMember($member->member_id);

        $request->session()->put('member_context_id', $member->member_id);

        $approvedPackage = \App\Models\PackagePurchase::query()
            ->where('member_id', $member->member_id)
            ->where('status', \App\Models\PackagePurchase::APPROVED)
            ->latest('reviewed_at')
            ->first();
        $recentPurchases = \App\Models\PackagePurchase::query()
            ->where('member_id', $member->member_id)
            ->latest('submitted_at')
            ->limit(5)
            ->get();

        $rewardPopupCampaign = null;
        if (! $request->routeIs('admin.member-panel')
            && $request->session()->pull('reward_popup_pending') === true) {
            $dismissed = array_map('intval', (array) $request->session()->get('reward_popup_dismissed', []));
            $candidate = \App\Models\RewardCampaign::query()
                ->promotableForLogin()
                ->when($dismissed !== [], fn ($query) => $query->whereNotIn('id', $dismissed))
                ->first();
            if ($candidate) {
                $rewardPopupCampaign = $candidate;
                $dismissed[] = (int) $candidate->id;
                $request->session()->put('reward_popup_dismissed', array_values(array_unique($dismissed)));
            }
        }

        $tourInterest = app(\App\Services\TourInterestService::class)->activeForMember($member->member_id);

        return view('member.dashboard', [
            'member' => $member,
            'approvedPackage' => $approvedPackage,
            'recentPurchases' => $recentPurchases,
            'rewardPopupCampaign' => $rewardPopupCampaign,
            'tourInterest' => $tourInterest,
            'packageOptions' => \App\Models\Package::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'directReferrals' => Member::where('sponsor_id', $member->member_id)->count(),
            'metrics' => [
                'totalInvestment' => $totalInvestment,
                'activeInvestment' => $activeInvestment,
                'remainingBalance' => max(0, $totalInvestment - $withdrawnAmount),
                'roiWallet' => (float) $member->roi_wallet_amount,
                'workingWallet' => (float) $member->working_wallet_amount,
                'walletStored' => app(\App\Services\SpendableWallet::class)->stored($member),
                'walletAvailable' => app(\App\Services\SpendableWallet::class)->available($member),
                'walletReserved' => app(\App\Services\SpendableWallet::class)->reserved($member),
                'salaryWallet' => (float) ($member->salary_wallet_amount ?? 0),
                'activationWallet' => (float) $member->activation_wallet_amount,
                'roiIncome' => (float) bcadd(
                    bcadd(
                        (string) RoiTransaction::where('member_id', $member->member_id)->sum('income_amount'),
                        (string) PackageRoiAccrual::where('member_id', $member->member_id)->sum('amount'),
                        4
                    ),
                    \Illuminate\Support\Facades\Schema::hasTable('package_roi_day_adjustments')
                        ? (string) (\App\Models\PackageRoiDayAdjustment::query()
                            ->where('member_id', $member->member_id)
                            ->where('status', 'accrued')
                            ->sum('adjustment_amount') ?? '0')
                        : '0',
                    4
                ),
                'levelIncome' => (float) bcadd(
                    (string) LevelCommissionTransaction::where('member_id', $member->member_id)->sum('income_amount'),
                    (string) PackageLevelAccrual::where('member_id', $member->member_id)->sum('amount'),
                    4
                ),
                'salaryIncome' => 0,
                'activeMembers' => Member::where('sponsor_id', $member->member_id)->where('status', 'active')->count(),
                'inactiveMembers' => Member::where('sponsor_id', $member->member_id)->where('status', 'inactive')->count(),
                'rank' => $rankData['current_rank']?->name ?? 'Unranked',
                'rankSummary' => $rankData,
                'packageBusiness' => $packageBusiness,
                'levelUnlock' => $levelUnlock,
                'fundSummary' => $fundSummary,
                'teamActiveInvestment' => $teamActiveInvestment,
                'teamInactiveInvestment' => $teamInactiveInvestment,
                'teamActiveInvestmentRatio' => $teamActiveInvestment . ':'. $teamInactiveInvestment,
                'totalWithdrawal' => $withdrawnAmount,
                'packagePurchases' => \App\Support\CommerceTotals::sums(\App\Models\PackagePurchase::class, null, $member->member_id),
                'referralUrl' => route('member.register', ['sponsor_id' => $member->member_id]),
            ],
        ]);
    }

    protected function descendantMemberIds(string $memberId): array
    {
        $ids = [];
        $pending = [$memberId];

        while ($pending !== []) {
            $children = Member::whereIn('sponsor_id', $pending)->pluck('member_id')->all();
            $children = array_values(array_diff($children, $ids, [$memberId]));

            if ($children === []) {
                break;
            }

            $ids = array_merge($ids, $children);
            $pending = $children;
        }

        return $ids === [] ? [$memberId] : array_merge([$memberId], $ids);
    }

    protected function memberList(Request $request, string $status, string $view)
    {
        $query = Member::where('status', $status)
            ->with('directoryPackagePurchases')
            ->withSum(['investments as investment_amount' => function ($investmentQuery) {
                $investmentQuery->where('status', 'active')->where('amount', '>=', 100);
            }], 'amount')
            ->withExists([
                'packagePurchases as has_approved_package' => fn ($purchaseQuery) => $purchaseQuery->where('status', \App\Models\PackagePurchase::APPROVED),
                'packagePurchases as has_pending_package' => fn ($purchaseQuery) => $purchaseQuery->where('status', \App\Models\PackagePurchase::PENDING),
            ]);

        $memberName = trim((string) $request->query('member_name', ''));
        $memberId = trim((string) $request->query('member_id', ''));

        if ($memberName !== '') {
            $query->where(function ($memberQuery) use ($memberName) {
                $memberQuery->where('member_name', 'like', '%' . $memberName . '%')
                    ->orWhere('email', 'like', '%' . $memberName . '%')
                    ->orWhere('mobile_no', 'like', '%' . $memberName . '%')
                    ->orWhere('sponsor_id', 'like', '%' . $memberName . '%')
                    ->orWhere('sponsor_name', 'like', '%' . $memberName . '%');
            });
        }

        if ($memberId !== '') {
            $query->where('member_id', 'like', '%' . $memberId . '%');
        }

        $members = $query->orderByDesc('created_at')
            ->paginate(30)
            ->withQueryString();
        $members->setCollection(collect($this->formatMembers($members->getCollection())));
        $members->getCollection()->transform(function (array $member, int $index) use ($members) {
            $member['serial'] = ($members->currentPage() - 1) * $members->perPage() + $index + 1;

            return $member;
        });

        $statusCounts = Member::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $activeMemberCount = (int) $statusCounts->get('active', 0);
        $inactiveMemberCount = (int) $statusCounts->get('inactive', 0);
        $totalMembers = (int) Member::query()->count();
        $approvedPackageCount = \App\Models\PackagePurchase::query()
            ->where('status', \App\Models\PackagePurchase::APPROVED)
            ->distinct()
            ->count('member_id');

        return view($view, compact(
            'members',
            'memberName',
            'memberId',
            'activeMemberCount',
            'inactiveMemberCount',
            'totalMembers',
            'approvedPackageCount',
        ));
    }

    public function export(Request $request, string $status)
    {
        abort_unless(in_array($status, ['active', 'inactive'], true), 404);

        $query = Member::where('status', $status)
            ->withSum(['investments as investment_amount' => function ($investmentQuery) {
                $investmentQuery->where('status', 'active')->where('amount', '>=', 100);
            }], 'amount');

        $memberName = trim((string) $request->query('member_name', ''));
        $memberId = trim((string) $request->query('member_id', ''));

        if ($memberName !== '') {
            $query->where(function ($memberQuery) use ($memberName) {
                $memberQuery->where('member_name', 'like', '%' . $memberName . '%')
                    ->orWhere('email', 'like', '%' . $memberName . '%')
                    ->orWhere('mobile_no', 'like', '%' . $memberName . '%')
                    ->orWhere('sponsor_id', 'like', '%' . $memberName . '%')
                    ->orWhere('sponsor_name', 'like', '%' . $memberName . '%');
            });
        }

        if ($memberId !== '') {
            $query->where('member_id', 'like', '%' . $memberId . '%');
        }

        $members = $query->orderByDesc('created_at')->get();

        return response()->streamDownload(function () use ($members) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Serial No', 'Member ID', 'Member Name', 'Joining Date', 'Sponsor ID', 'Sponsor Name', 'Email', 'Mobile No', 'Account Status', 'Investment Amount (USDT)']);

            foreach ($members as $index => $member) {
                fputcsv($output, [
                    $index + 1,
                    $member->member_id,
                    $member->member_name,
                    $member->created_at?->format('d-M-Y') ?? 'N/A',
                    $member->sponsor_id,
                    $member->sponsor_name,
                    $member->email,
                    $member->mobile_no,
                    $member->status === 'active' ? 'Active' : 'Inactive',
                    $this->formatUsdt($member->investment_amount ?? 0),
                ]);
            }

            fclose($output);
        }, $status . '-members-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function registration()
    {
        $generatedMemberId = session('generated_member_id');

        if (empty($generatedMemberId)) {
            $generatedMemberId = $this->generateMemberId();
            session()->put('generated_member_id', $generatedMemberId);
        }

        $members = Member::select('member_id', 'member_name')
            ->orderBy('member_id')
            ->get()
            ->map(function ($member) {
                return [
                    'member_id' => $member->member_id,
                    'member_name' => $member->member_name,
                ];
            })
            ->all();

        $defaultSponsorId = $this->resolveSponsorId();

        return view('admin.members.member_registration', [
            'members' => $members,
            'generated_member_id' => $generatedMemberId,
            'default_sponsor_id' => $defaultSponsorId,
            'default_sponsor_name' => $this->resolveSponsorName($defaultSponsorId),
        ]);
    }

    protected function formatUsdt($amount): string
    {
        return \App\Support\MoneyDisplay::usdt($amount);
    }

    private function withPasswordSetupNotice(RedirectResponse $redirect, Member $member, MailDeliveryNotice $notice, string $title): RedirectResponse
    {
        return $redirect
            ->with('registration_notice', [
                'tone' => $notice->accepted ? 'success' : 'warning',
                'title' => $title,
                'member_id' => $member->member_id,
                'email_status' => $notice->accepted
                    ? 'Mail server accepted the password setup email. Inbox delivery is not confirmed.'
                    : $this->passwordSetupFailure($notice),
            ])
            ->with('password_setup_member_id', $member->member_id);
    }

    private function passwordSetupFailure(MailDeliveryNotice $notice): string
    {
        return match ($notice->status) {
            'authentication' => 'The mail server rejected the sender login. The password setup email was not accepted.',
            'timeout' => 'The mail server did not respond in time. The password setup email was not accepted.',
            'queued' => 'The password setup email was queued and has not been accepted by the mail server.',
            'not_smtp' => 'Mail is not configured for SMTP. The password setup email was not accepted.',
            default => 'The mail server did not accept the password setup email.',
        };
    }

    protected function memberValidationRules(?Member $member = null): array
    {
        return [
            'member_name' => Member::nameRules(),
            'sponsor_id' => ['nullable', 'string'],
            'wallet_address' => ['nullable', 'string', 'max:255'],
            'mobile_no' => $member
                ? ['required', 'string', 'regex:/^[0-9+\-\s]+$/', 'min:10', 'max:15', app(MemberPhoneAccountPolicy::class)->validationRule($member->member_id)]
                : ['required', 'string', 'regex:/^[0-9+\-\s]+$/', 'min:10', 'max:15', app(MemberPhoneAccountPolicy::class)->validationRule()],
            'email' => $member
                ? ['required', 'email', app(MemberEmailAccountPolicy::class)->validationRule($member->member_id)]
                : ['required', 'email', app(MemberEmailAccountPolicy::class)->validationRule()],
            'password' => $member
                ? ['nullable', 'string', 'min:6']
                : ['nullable', 'string', 'min:6', 'confirmed'],
        ];
    }

    public function update(Request $request)
    {
        $member = null;
        $fundSummary = null;
        $paymentControl = null;
        $paymentEvents = collect();
        $paymentIntegrationAuthorized = false;
        $suggestedPaymentEffectiveFrom = null;
        $memberId = trim((string) $request->query('member_id', ''));
        if ($memberId !== '') {
            $member = Member::query()->where('member_id', $memberId)->first();
            if ($member) {
                $fundSummary = app(MemberFundSummary::class)->forMember($member);
                $payments = app(\App\Services\MemberPaymentControlService::class);
                $paymentControl = $payments->controlFor($member->member_id);
                $paymentEvents = \App\Models\MemberPaymentControlEvent::query()
                    ->with('actor')
                    ->where('member_id', $member->member_id)
                    ->orderByDesc('id')
                    ->limit(25)
                    ->get();
                $paymentIntegrationAuthorized = $payments->financialIntegrationAuthorized();
                $suggestedPaymentEffectiveFrom = $payments->suggestEffectiveFrom();
            }
        }
        $walletTransactions = $member
            ? WalletLedgerEntry::query()->where('member_id', $member->member_id)->latest('id')->limit(10)->get()
            : collect();

        return view('admin.members.member_update', [
            'member' => $member,
            'fundSummary' => $fundSummary,
            'walletTransactions' => $walletTransactions,
            'paymentControl' => $paymentControl,
            'paymentEvents' => $paymentEvents,
            'paymentIntegrationAuthorized' => $paymentIntegrationAuthorized,
            'suggestedPaymentEffectiveFrom' => $suggestedPaymentEffectiveFrom,
        ]);
    }

    public function fetchMemberDetails(Request $request)
    {
        $memberId = trim((string) $request->query('member_id', ''));
        $member = Member::where('member_id', $memberId)->first();

        if (! $member) {
            return response()->json([
                'message' => 'Member not found.',
            ], 404);
        }

        $member->load('directoryPackagePurchases');
        $packageDisplay = $member->packageDirectoryDisplay();
        $fundSummary = app(MemberFundSummary::class)->forMember($member);
        $walletTransactions = WalletLedgerEntry::query()
            ->where('member_id', $member->member_id)
            ->latest('id')
            ->limit(10)
            ->get(['reference', 'wallet', 'direction', 'amount', 'opening_balance', 'closing_balance', 'created_at']);

        return response()->json([
            'member_id' => $member->member_id,
            'sponsor_id' => $member->sponsor_id,
            'sponsor_name' => $member->sponsor_name,
            'name' => $member->member_name,
            'wallet' => $member->wallet_address,
            'mobile' => $member->mobile_no,
            'email' => $member->email,
            'account_status' => $member->status,
            'registered_at' => $member->created_at?->format('d M Y'),
            'direct_referrals' => $member->sponsoredMembers()->count(),
            'package_status' => $packageDisplay['badge'],
            'package_lines' => $packageDisplay['lines'],
            'email_account_count' => app(MemberEmailAccountPolicy::class)->count((string) $member->email),
            'phone_account_count' => app(MemberPhoneAccountPolicy::class)->count((string) $member->mobile_no),
            'fund_summary' => $fundSummary,
            'wallet_transactions' => $walletTransactions->map(fn (WalletLedgerEntry $entry): array => [
                'reference' => $entry->reference,
                'wallet' => $entry->wallet,
                'direction' => $entry->direction,
                'amount' => (string) $entry->amount,
                'opening_balance' => $entry->opening_balance === null ? null : (string) $entry->opening_balance,
                'closing_balance' => $entry->closing_balance === null ? null : (string) $entry->closing_balance,
                'created_at' => $entry->created_at?->timezone('Asia/Kolkata')->format('d M Y, H:i'),
            ])->all(),
        ]);
    }

    public function checkMemberIdAvailability(Request $request)
    {
        $memberId = trim((string) $request->query('member_id', ''));
        $currentMemberId = trim((string) $request->query('current_member_id', ''));

        if ($memberId === '') {
            return response()->json([
                'available' => false,
                'message' => 'Member ID is required.',
            ]);
        }

        if (! preg_match('/^ST\d{6}$/', $memberId)) {
            return response()->json([
                'available' => false,
                'message' => 'Invalid Member ID format.',
            ]);
        }

        if ($currentMemberId !== '' && strtoupper($currentMemberId) === strtoupper($memberId)) {
            return response()->json([
                'available' => true,
                'message' => 'Member ID is available.',
            ]);
        }

        $exists = Member::where('member_id', $memberId)->exists();

        return response()->json([
            'available' => ! $exists,
            'message' => $exists ? 'This Member ID already exists.' : 'Member ID is available.',
        ]);
    }

    public function checkSponsorIdAvailability(Request $request)
    {
        $sponsorId = trim((string) $request->query('sponsor_id', ''));

        if ($sponsorId === '') {
            return response()->json([
                'exists' => false,
                'message' => 'Sponsor ID is required.',
            ]);
        }

        if ($sponsorId === 'ST666666') {
            return response()->json([
                'exists' => true,
                'sponsor_name' => 'Admin',
                'message' => 'Sponsor ID is valid.',
            ]);
        }

        $member = Member::where('member_id', $sponsorId)->first();

        if (! $member) {
            return response()->json([
                'exists' => false,
                'message' => 'Invalid Sponsor ID.',
            ]);
        }

        return response()->json([
            'exists' => true,
            'sponsor_name' => $member->member_name,
            'message' => 'Sponsor ID is valid.',
        ]);
    }

    public function store(Request $request)
    {
        $wallet = trim((string) $request->input('wallet_address'));
        $request->merge([
            'member_name' => trim((string) $request->input('member_name')),
            'sponsor_id' => strtoupper(trim((string) $request->input('sponsor_id'))),
            'email' => mb_strtolower(trim((string) $request->input('email')), 'UTF-8'),
            'mobile_no' => trim((string) $request->input('mobile_no')),
            'wallet_address' => $wallet === '' ? null : $wallet,
        ]);

        $validated = $request->validate($this->memberValidationRules());

        $result = app(MemberRegistrationService::class)->register($validated, [
            'allow_admin_sponsor' => true,
            'blank_sponsor_uses_admin' => true,
        ]);
        $member = $result['member'];
        $notice = app(MemberPasswordSetupMailer::class)->send($member);

        $request->session()->forget('generated_member_id');

        return $this->withPasswordSetupNotice(
            redirect()->route('admin.members.registration'),
            $member,
            $notice,
            'Registration successful',
        );
    }

    public function resendPasswordSetup(Request $request, MemberPasswordSetupMailer $mailer): RedirectResponse
    {
        $memberId = strtoupper(trim((string) $request->input('member_id')));
        $member = Member::query()->where('member_id', $memberId)->first();

        if ($member === null) {
            return back()->withErrors(['member_id' => 'Member not found. No account was created.']);
        }

        return $this->withPasswordSetupNotice(
            back(),
            $member,
            $mailer->send($member),
            'No new member was created.',
        );
    }

    public function updateMember(Request $request)
    {
        $memberId = trim((string) $request->input('member_id'));
        $wallet = trim((string) $request->input('wallet_address'));
        $request->merge([
            'member_id' => $memberId,
            'member_name' => trim((string) $request->input('member_name')),
            'email' => trim((string) $request->input('email')),
            'mobile_no' => trim((string) $request->input('mobile_no')),
            'wallet_address' => $wallet === '' ? null : $wallet,
        ]);

        $request->validate([
            'member_id' => ['required', 'string', 'min:6', 'exists:members,member_id'],
        ]);

        $member = Member::where('member_id', $memberId)->first();

        if (! $member) {
            return back()->withErrors(['member_id' => 'Member not found.'])->withInput();
        }

        $validated = $request->validate($this->memberValidationRules($member));
        $email = mb_strtolower(trim((string) $validated['email']), 'UTF-8');
        $mobileNoValue = trim((string) $validated['mobile_no']);

        DB::transaction(function () use ($member, $email, $mobileNoValue, $validated, $request): void {
            app(MemberEmailAccountPolicy::class)->lockAndAssertAvailable($email, $member->member_id);
            app(MemberPhoneAccountPolicy::class)->lockAndAssertAvailable($mobileNoValue, $member->member_id);

            $memberData = [
                'member_name' => $validated['member_name'],
                'wallet_address' => $validated['wallet_address'] ?? null,
                'mobile_no' => $mobileNoValue,
                'normalized_mobile' => app(MemberPhoneAccountPolicy::class)->normalize($mobileNoValue) ?: null,
                'email' => $email,
                'normalized_email' => $email,
            ];

            if ($request->filled('password')) {
                $memberData['password'] = bcrypt($validated['password']);
            }

            $member->update($memberData);
        });

        return redirect()->route('admin.members.update', ['member_id' => $member->member_id])
            ->with('success', 'Member profile updated successfully.');
    }
}
