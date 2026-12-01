<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MemberPhoneAccountPolicy
{
    public const LIMIT = 5;

    public function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 1);
        }

        return $digits;
    }

    public function count(string $phone): int
    {
        $normalized = $this->normalize($phone);
        if ($normalized === '') {
            return 0;
        }

        if (Schema::hasColumn('members', 'normalized_mobile')) {
            return (int) DB::table('members')
                ->where('normalized_mobile', $normalized)
                ->count();
        }

        return (int) DB::table('members')
            ->get(['mobile_no'])
            ->filter(fn (object $member): bool => $this->normalize((string) $member->mobile_no) === $normalized)
            ->count();
    }

    public function assertAvailable(string $phone, ?string $exceptMemberId = null): void
    {
        $normalized = $this->normalize($phone);
        if ($normalized === '') {
            return;
        }

        if ($exceptMemberId !== null) {
            $existing = DB::table('members')->where('member_id', $exceptMemberId)->first();
            if ($existing !== null) {
                $existingNormalized = Schema::hasColumn('members', 'normalized_mobile')
                    && filled($existing->normalized_mobile ?? null)
                    ? (string) $existing->normalized_mobile
                    : $this->normalize((string) $existing->mobile_no);
                // Keep existing contact even when historical cohort already exceeds the limit.
                if ($existingNormalized === $normalized) {
                    return;
                }
            }
        }

        if ($this->count($normalized) >= self::LIMIT) {
            throw ValidationException::withMessages([
                'mobile_no' => 'This phone number has already reached the maximum limit of 5 member accounts.',
            ]);
        }
    }

    public function lockAndAssertAvailable(string $phone, ?string $exceptMemberId = null): void
    {
        $normalized = $this->normalize($phone);
        if ($normalized === '') {
            return;
        }

        if (Schema::hasTable('member_phone_account_locks')) {
            DB::table('member_phone_account_locks')->insertOrIgnore([
                'normalized_mobile' => $normalized,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('member_phone_account_locks')
                ->where('normalized_mobile', $normalized)
                ->lockForUpdate()
                ->firstOrFail();
        }

        $this->assertAvailable($normalized, $exceptMemberId);
    }

    public function validationRule(?string $exceptMemberId = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($exceptMemberId): void {
            try {
                $this->assertAvailable((string) $value, $exceptMemberId);
            } catch (ValidationException $exception) {
                $messages = $exception->errors()['mobile_no'] ?? [];
                $fail($messages[0] ?? 'This phone number has already reached the maximum limit of 5 member accounts.');
            }
        };
    }
}
