<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\User;
use App\Services\MemberEmailAccountPolicy;
use App\Services\MemberPhoneAccountPolicy;
use App\Services\MemberRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MemberPhoneAccountLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalized_phone_allows_five_accounts_and_blocks_sixth(): void
    {
        Mail::fake();
        $created = [];

        for ($index = 1; $index <= 5; $index++) {
            $result = app(MemberRegistrationService::class)->register([
                'member_name' => 'Phone Member '.$index,
                'sponsor_id' => 'ST666666',
                'mobile_no' => $index % 2 === 0 ? '98765-43210' : ' 98765 43210 ',
                'email' => 'phone'.$index.'@example.com',
            ], [
                'allow_admin_sponsor' => true,
                'blank_sponsor_uses_admin' => true,
            ]);
            $created[] = $result['member'];
        }

        $this->assertSame(5, app(MemberPhoneAccountPolicy::class)->count('9876543210'));
        $this->assertCount(5, collect($created)->pluck('member_id')->unique());
        $this->assertSame('9876543210', (string) $created[0]->fresh()->normalized_mobile);

        try {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'Phone Member Six',
                'sponsor_id' => 'ST666666',
                'mobile_no' => '+91 98765-43210',
                'email' => 'phone6@example.com',
            ], ['allow_admin_sponsor' => true]);
            $this->fail('The sixth phone account must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'This phone number has already reached the maximum limit of 5 member accounts.',
                $exception->errors()['mobile_no'][0]
            );
        }

        $this->assertSame(5, app(MemberPhoneAccountPolicy::class)->count('+91-98765-43210'));
    }

    public function test_email_and_phone_limits_are_independent(): void
    {
        Mail::fake();

        for ($index = 1; $index <= 5; $index++) {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'Shared Email '.$index,
                'sponsor_id' => 'ST666666',
                'mobile_no' => '911110'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                'email' => 'shared-combo@example.com',
            ], ['allow_admin_sponsor' => true]);
        }

        for ($index = 1; $index <= 5; $index++) {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'Shared Phone '.$index,
                'sponsor_id' => 'ST666666',
                'mobile_no' => '9222222222',
                'email' => 'phone-combo'.$index.'@example.com',
            ], ['allow_admin_sponsor' => true]);
        }

        $this->assertSame(5, app(MemberEmailAccountPolicy::class)->count('shared-combo@example.com'));
        $this->assertSame(5, app(MemberPhoneAccountPolicy::class)->count('9222222222'));

        try {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'Email Over Cap',
                'sponsor_id' => 'ST666666',
                'mobile_no' => '9333333333',
                'email' => 'shared-combo@example.com',
            ], ['allow_admin_sponsor' => true]);
            $this->fail('Email sixth must fail independently.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
            $this->assertArrayNotHasKey('mobile_no', $exception->errors());
        }

        try {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'Phone Over Cap',
                'sponsor_id' => 'ST666666',
                'mobile_no' => '9222222222',
                'email' => 'fresh-combo@example.com',
            ], ['allow_admin_sponsor' => true]);
            $this->fail('Phone sixth must fail independently.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mobile_no', $exception->errors());
            $this->assertArrayNotHasKey('email', $exception->errors());
        }
    }

    public function test_admin_update_allows_same_phone_but_blocks_when_five_others_exist(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);

        $member = Member::query()->create([
            'member_id' => 'ST700001',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Self Phone',
            'mobile_no' => '9444444444',
            'email' => 'self-phone@example.com',
            'status' => 'active',
        ]);

        $this->post(route('admin.members.update-member'), [
            'member_id' => $member->member_id,
            'member_name' => 'Self Phone Updated',
            'mobile_no' => '94444-44444',
            'email' => 'self-phone@example.com',
        ])->assertRedirect(route('admin.members.update', ['member_id' => $member->member_id]));

        $this->assertSame('9444444444', (string) $member->fresh()->normalized_mobile);

        foreach (range(1, 5) as $index) {
            Member::query()->create([
                'member_id' => 'ST70001'.$index,
                'sponsor_id' => 'ST666666',
                'sponsor_name' => 'Admin',
                'member_name' => 'Other Phone '.$index,
                'mobile_no' => '9555555555',
                'email' => 'other-phone'.$index.'@example.com',
                'status' => 'inactive',
            ]);
        }

        $this->post(route('admin.members.update-member'), [
            'member_id' => $member->member_id,
            'member_name' => 'Self Phone Updated',
            'mobile_no' => '9555555555',
            'email' => 'self-phone@example.com',
        ])->assertSessionHasErrors([
            'mobile_no' => 'This phone number has already reached the maximum limit of 5 member accounts.',
        ]);

        $this->assertSame('9444444444', (string) $member->fresh()->normalized_mobile);
    }

    public function test_public_registration_blocks_sixth_phone_account(): void
    {
        Mail::fake();
        Member::query()->create([
            'member_id' => 'ST710000',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Sponsor',
            'mobile_no' => '9666666660',
            'email' => 'sponsor-phone@example.com',
            'status' => 'active',
        ]);

        $names = ['Public Phone One', 'Public Phone Two', 'Public Phone Three', 'Public Phone Four', 'Public Phone Five'];
        foreach ($names as $index => $name) {
            $this->post(route('member.register.store'), [
                'sponsor_id' => 'ST710000',
                'member_name' => $name,
                'mobile_no' => '9666666666',
                'email' => 'public-phone'.($index + 1).'@example.com',
            ])->assertRedirect(route('member.register'));
        }

        $this->post(route('member.register.store'), [
            'sponsor_id' => 'ST710000',
            'member_name' => 'Public Phone Six',
            'mobile_no' => '96666 66666',
            'email' => 'public-phone6@example.com',
        ])->assertSessionHasErrors([
            'mobile_no' => 'This phone number has already reached the maximum limit of 5 member accounts.',
        ]);

        $this->assertSame(5, app(MemberPhoneAccountPolicy::class)->count('9666666666'));
    }

    public function test_concurrent_phone_lock_serializes_sixth_registration(): void
    {
        Mail::fake();

        for ($index = 1; $index <= 4; $index++) {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'Lock Phone '.$index,
                'sponsor_id' => 'ST666666',
                'mobile_no' => '9777777777',
                'email' => 'lock-phone'.$index.'@example.com',
            ], ['allow_admin_sponsor' => true]);
        }

        $accepted = 0;
        $rejected = 0;

        DB::transaction(function () use (&$accepted, &$rejected): void {
            try {
                app(MemberRegistrationService::class)->register([
                    'member_name' => 'Lock Phone Five',
                    'sponsor_id' => 'ST666666',
                    'mobile_no' => '9777777777',
                    'email' => 'lock-phone5@example.com',
                ], ['allow_admin_sponsor' => true]);
                $accepted++;
            } catch (ValidationException) {
                $rejected++;
            }

            try {
                app(MemberRegistrationService::class)->register([
                    'member_name' => 'Lock Phone Six',
                    'sponsor_id' => 'ST666666',
                    'mobile_no' => '9777777777',
                    'email' => 'lock-phone6@example.com',
                ], ['allow_admin_sponsor' => true]);
                $accepted++;
            } catch (ValidationException) {
                $rejected++;
            }
        });

        $this->assertSame(1, $accepted);
        $this->assertSame(1, $rejected);
        $this->assertSame(5, app(MemberPhoneAccountPolicy::class)->count('9777777777'));
        $this->assertTrue(DB::table('member_phone_account_locks')->where('normalized_mobile', '9777777777')->exists());
    }
}
