<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\MailDeliveryNotice;
use App\Services\MemberPasswordSetupMailer;
use App\Services\MemberRegistrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Services\MemberEmailAccountPolicy;
use App\Services\MemberPhoneAccountPolicy;
use Illuminate\View\View;

class NewMemberRegistrationController extends Controller
{
    public function create(Request $request): View
    {
        $member = $this->currentMember($request);
        $requestedSponsorId = strtoupper(trim((string) $request->session()->getOldInput('sponsor_id', '')));
        $selectedSponsor = app(MemberRegistrationService::class)
            ->isAuthorizedNetworkSponsor($member->member_id, $requestedSponsorId)
            ? Member::query()->where('member_id', $requestedSponsorId)->first()
            : null;
        $selectedSponsor ??= $member;

        return view('member.create-member.new-member-registration', [
            'member' => $member,
            'generated_member_id' => app(MemberRegistrationService::class)->previewMemberId(),
            'default_sponsor_id' => $member->member_id,
            'default_sponsor_name' => $member->member_name,
            'selected_sponsor_id' => $selectedSponsor->member_id,
            'selected_sponsor_name' => $selectedSponsor->member_name,
        ]);
    }

    public function checkSponsor(Request $request): JsonResponse
    {
        $currentMember = $this->currentMember($request);
        $sponsorId = strtoupper(trim((string) $request->query('sponsor_id', '')));

        if ($sponsorId === '') {
            return response()->json([
                'exists' => false,
                'message' => 'Sponsor ID is required.',
            ]);
        }

        $sponsor = app(MemberRegistrationService::class)
            ->isAuthorizedNetworkSponsor($currentMember->member_id, $sponsorId)
            ? Member::query()->where('member_id', $sponsorId)->first()
            : null;

        return response()->json([
            'exists' => $sponsor !== null,
            'sponsor_name' => $sponsor?->member_name,
            'message' => $sponsor ? 'Sponsor ID is valid.' : 'Unauthorized sponsor ID.',
        ]);
    }

    public function searchSponsors(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $member = $this->currentMember($request);
        $queryText = trim((string) ($validated['q'] ?? ''));
        $page = (int) ($validated['page'] ?? 1);
        $pattern = '%'.$queryText.'%';
        $countSql = <<<'SQL'
WITH RECURSIVE authorized_members(member_id) AS (
    SELECT member_id FROM members WHERE member_id = ?
    UNION
    SELECT children.member_id
    FROM members AS children
    INNER JOIN authorized_members AS ancestors ON children.sponsor_id = ancestors.member_id
)
SELECT COUNT(*) AS aggregate
FROM members
INNER JOIN authorized_members ON authorized_members.member_id = members.member_id
WHERE members.member_id LIKE ? OR members.member_name LIKE ?
SQL;
        $pageSql = <<<'SQL'
WITH RECURSIVE authorized_members(member_id) AS (
    SELECT member_id FROM members WHERE member_id = ?
    UNION
    SELECT children.member_id
    FROM members AS children
    INNER JOIN authorized_members AS ancestors ON children.sponsor_id = ancestors.member_id
)
SELECT members.member_id, members.member_name
FROM members
INNER JOIN authorized_members ON authorized_members.member_id = members.member_id
WHERE members.member_id LIKE ? OR members.member_name LIKE ?
ORDER BY members.member_name, members.member_id
LIMIT ? OFFSET ?
SQL;
        $total = (int) DB::selectOne($countSql, [$member->member_id, $pattern, $pattern])->aggregate;
        $pageItems = DB::select($pageSql, [
            $member->member_id,
            $pattern,
            $pattern,
            20,
            ($page - 1) * 20,
        ]);

        return response()->json([
            'data' => $pageItems,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / 20)),
            'total' => $total,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $wallet = trim((string) $request->input('wallet_address'));
        $request->merge([
            'sponsor_id' => strtoupper(trim((string) $request->input('sponsor_id'))),
            'member_name' => trim((string) $request->input('member_name')),
            'email' => mb_strtolower(trim((string) $request->input('email')), 'UTF-8'),
            'mobile_no' => trim((string) $request->input('mobile_no')),
            'wallet_address' => $wallet === '' ? null : $wallet,
        ]);

        $currentMember = $this->currentMember($request);

        $validator = Validator::make($request->all(), [
            'member_name' => Member::nameRules(),
            'sponsor_id' => ['required', 'string', 'exists:members,member_id'],
            'email' => ['required', 'email', app(MemberEmailAccountPolicy::class)->validationRule()],
            'mobile_no' => ['required', 'string', 'regex:/^[0-9+\-\s]+$/', 'min:10', 'max:15', app(MemberPhoneAccountPolicy::class)->validationRule()],
            'wallet_address' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:6', 'confirmed'],
        ], [
            'sponsor_id.in' => 'Unauthorized sponsor ID.',
        ]);

        if ($validator->fails()) {
            return redirect()->route('member.registration')->withErrors($validator)->withInput();
        }

        $validated = $validator->validated();
        $result = app(MemberRegistrationService::class)->register($validated, [
            'network_root' => $currentMember,
        ]);
        $member = $result['member'];
        $notice = app(MemberPasswordSetupMailer::class)->send($member);

        return $this->withPasswordSetupNotice(
            redirect()->route('member.registration'),
            $member,
            $notice,
            'Registration successful. The new account is inactive. Member ID: '.$member->member_id.'. Package benefits stay locked until activation is verified.',
        )
            ->with('registration_receipt', [
                'member_id' => $member->member_id,
                'member_name' => $member->member_name,
                'sponsor_id' => $member->sponsor_id,
                'status' => 'Inactive',
            ]);
    }

    public function resendPasswordSetup(Request $request, MemberPasswordSetupMailer $mailer): RedirectResponse
    {
        $currentMember = $this->currentMember($request);
        $memberId = strtoupper(trim((string) $request->input('member_id')));
        $member = Member::query()->where('member_id', $memberId)->where('sponsor_id', $currentMember->member_id)->first();

        if ($member === null) {
            return back()->withErrors(['member_id' => 'That member is not in your direct registrations. No account was created.']);
        }

        return $this->withPasswordSetupNotice(
            back(),
            $member,
            $mailer->send($member),
            'No new member was created.',
        );
    }

    private function withPasswordSetupNotice(RedirectResponse $redirect, Member $member, MailDeliveryNotice $notice, string $success): RedirectResponse
    {
        return $redirect
            ->with('success', $success)
            ->with('mail_notice', $notice->sentence($member->email))
            ->with('mail_accepted', $notice->accepted)
            ->with('password_setup_member_id', $member->member_id);
    }

    private function currentMember(Request $request): Member
    {
        return Member::where('member_id', \App\Support\MemberContext::id($request))->firstOrFail();
    }
}
