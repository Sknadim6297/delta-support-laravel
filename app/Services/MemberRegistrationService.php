<?php

namespace App\Services;

use App\Models\Member;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MemberRegistrationService
{
    public const ADMIN_SPONSOR_ID = 'ST666666';

    public function __construct(
        private readonly ?SponsorChain $sponsors = null,
        private readonly ?MemberEmailAccountPolicy $emailPolicy = null,
        private readonly ?MemberPhoneAccountPolicy $phonePolicy = null,
    ) {
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{allow_admin_sponsor?: bool, blank_sponsor_uses_admin?: bool, locked_sponsor?: ?Member, network_root?: ?Member, generate_password?: bool}  $options
     * @return array{member: Member, temporary_password: ?string}
     */
    public function register(array $input, array $options = []): array
    {
        $mobile = trim((string) ($input['mobile_no'] ?? ''));
        $networkRoot = $options['network_root'] ?? null;
        $sponsor = $networkRoot instanceof Member ? ['id' => '', 'name' => ''] : $this->sponsor($input, $options);
        $temporaryPassword = ($options['generate_password'] ?? false) ? Str::random(12) : null;
        $password = $temporaryPassword ?? (filled($input['password'] ?? null) ? (string) $input['password'] : null);

        $member = $this->createMember([
            'sponsor_id' => $networkRoot instanceof Member
                ? strtoupper(trim((string) ($input['sponsor_id'] ?? '')))
                : $sponsor['id'],
            'sponsor_name' => $sponsor['name'],
            'member_name' => trim((string) $input['member_name']),
            'email' => trim((string) $input['email']),
            'mobile_no' => $mobile,
            'pan_card_no' => null,
            'wallet_address' => filled($input['wallet_address'] ?? null) ? trim((string) $input['wallet_address']) : null,
            'password' => $password === null ? null : Hash::make($password),
            'status' => 'inactive',
            'registered_by_member_id' => $networkRoot?->member_id,
        ], $networkRoot);

        return [
            'member' => $member,
            'temporary_password' => $temporaryPassword,
        ];
    }

    public function previewMemberId(): string
    {
        return $this->nextMemberId();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{allow_admin_sponsor?: bool, blank_sponsor_uses_admin?: bool, locked_sponsor?: ?Member}  $options
     * @return array{id: string, name: string}
     */
    private function sponsor(array $input, array $options): array
    {
        $locked = $options['locked_sponsor'] ?? null;
        $requested = strtoupper(trim((string) ($input['sponsor_id'] ?? '')));

        if ($locked instanceof Member) {
            if ($requested !== '' && $requested !== $locked->member_id) {
                throw ValidationException::withMessages([
                    'sponsor_id' => 'Unauthorized sponsor ID.',
                ]);
            }

            return [
                'id' => $locked->member_id,
                'name' => $locked->member_name,
            ];
        }

        $chain = $this->sponsors ?? new SponsorChain;

        if ($requested === '' && ($options['blank_sponsor_uses_admin'] ?? false)) {
            $requested = $chain->rootId();
        }

        if ($chain->isRoot($requested) && ($options['allow_admin_sponsor'] ?? false)) {
            return [
                'id' => $chain->rootId(),
                'name' => 'Admin',
            ];
        }

        $sponsor = $requested === '' ? null : Member::query()->where('member_id', $requested)->first();
        if (! $sponsor) {
            $message = ($options['blank_sponsor_uses_admin'] ?? false)
                ? 'Invalid Sponsor ID. Enter an existing Member ID or leave it blank to use the default sponsor.'
                : 'Invalid Sponsor ID.';

            throw ValidationException::withMessages([
                'sponsor_id' => $message,
            ]);
        }

        ($this->sponsors ?? new SponsorChain)->assertChainEnds($sponsor->member_id);

        return [
            'id' => $sponsor->member_id,
            'name' => $sponsor->member_name,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMember(array $attributes, ?Member $networkRoot = null): Member
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                return DB::transaction(function () use ($attributes, $networkRoot): Member {
                    if ($networkRoot instanceof Member) {
                        $sponsor = $this->networkSponsor($networkRoot->member_id, (string) ($attributes['sponsor_id'] ?? ''));
                        $attributes['sponsor_id'] = $sponsor->member_id;
                        $attributes['sponsor_name'] = $sponsor->member_name;
                        $attributes['registered_by_member_id'] = $networkRoot->member_id;
                    }

                    $emailPolicy = $this->emailPolicy ?? new MemberEmailAccountPolicy;
                    $phonePolicy = $this->phonePolicy ?? new MemberPhoneAccountPolicy;
                    $attributes['email'] = $emailPolicy->normalize((string) $attributes['email']);
                    $attributes['normalized_email'] = $attributes['email'];
                    $attributes['mobile_no'] = trim((string) $attributes['mobile_no']);
                    $attributes['normalized_mobile'] = $phonePolicy->normalize($attributes['mobile_no']) ?: null;
                    $emailPolicy->lockAndAssertAvailable($attributes['email']);
                    $phonePolicy->lockAndAssertAvailable($attributes['mobile_no']);
                    $attributes['member_id'] = $this->nextMemberId();

                    return Member::query()->create($attributes);
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 4 || ! str_contains($exception->getMessage(), 'member_id')) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('No available Member ID found.');
    }

    private function networkSponsor(string $networkRootId, string $requestedSponsorId): Member
    {
        $networkRootId = strtoupper(trim($networkRootId));
        $requestedSponsorId = strtoupper(trim($requestedSponsorId));
        $networkRoot = Member::query()
            ->where('member_id', $networkRootId)
            ->lockForUpdate()
            ->first();

        if ($networkRoot === null || $requestedSponsorId === '') {
            throw ValidationException::withMessages([
                'sponsor_id' => 'Unauthorized sponsor ID.',
            ]);
        }

        $sponsor = Member::query()
            ->where('member_id', $requestedSponsorId)
            ->lockForUpdate()
            ->first();

        if ($sponsor === null || ! $this->networkChainReachesRoot($sponsor->member_id, $networkRootId)) {
            throw ValidationException::withMessages([
                'sponsor_id' => 'Unauthorized sponsor ID.',
            ]);
        }

        return $sponsor;
    }

    public function isAuthorizedNetworkSponsor(string $networkRootId, string $sponsorId): bool
    {
        $networkRootId = strtoupper(trim($networkRootId));
        $sponsorId = strtoupper(trim($sponsorId));
        $networkRootExists = Member::query()->where('member_id', $networkRootId)->exists();
        $sponsorExists = Member::query()->where('member_id', $sponsorId)->exists();

        return $networkRootExists
            && $sponsorExists
            && $this->networkChainReachesRoot($sponsorId, $networkRootId);
    }

    private function networkChainReachesRoot(string $memberId, string $networkRootId): bool
    {
        $adminRootId = ($this->sponsors ?? new SponsorChain)->rootId();
        $cursor = strtoupper(trim($memberId));
        $networkRootId = strtoupper(trim($networkRootId));
        $seen = [];
        $foundNetworkRoot = false;

        while ($cursor !== $adminRootId) {
            if (isset($seen[$cursor])) {
                return false;
            }
            $seen[$cursor] = true;
            if ($cursor === $networkRootId) {
                $foundNetworkRoot = true;
            }

            $member = Member::query()
                ->where('member_id', $cursor)
                ->lockForUpdate()
                ->first(['member_id', 'sponsor_id']);

            if ($member === null || ! filled($member->sponsor_id)) {
                return false;
            }

            $cursor = strtoupper(trim((string) $member->sponsor_id));
        }

        return $foundNetworkRoot;
    }

    private function nextMemberId(): string
    {
        for ($counter = 100000; $counter <= 999999; $counter++) {
            $candidate = 'ST' . $counter;
            if ($candidate === self::ADMIN_SPONSOR_ID) {
                continue;
            }

            if (! Member::query()->where('member_id', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw new \RuntimeException('No available Member ID found.');
    }
}
