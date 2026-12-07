<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MemberPanelRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_sees_own_member_id_as_default_sponsor(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $this->memberSession($member);

        $this->get(route('member.registration'))
            ->assertOk()
            ->assertSee('value="ST100001"', false)
            ->assertSee('value="Rahul Das"', false);
    }

    public function test_member_cannot_register_with_an_unrelated_existing_sponsor(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $sponsor = $this->createMember('ST100002', 'Other Sponsor', 'sponsor@example.com');
        $this->memberSession($member);

        $this->from(route('member.registration'))
            ->post(route('member.registration.store'), [
                'member_name' => 'New Member',
                'sponsor_id' => $sponsor->member_id,
                'sponsor_name' => 'Forged Name',
                'email' => 'new@example.com',
                'mobile_no' => '9876543212',
            ])->assertRedirect(route('member.registration'))
            ->assertSessionHasErrors(['sponsor_id']);

        $this->assertDatabaseMissing('members', ['email' => 'new@example.com']);
    }

    public function test_invalid_sponsor_is_rejected(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $this->memberSession($member);

        $this->from(route('member.registration'))
            ->post(route('member.registration.store'), [
                'member_name' => 'New Member',
                'sponsor_id' => 'ST999999',
                'email' => 'new@example.com',
                'mobile_no' => '9876543212',
            ])
            ->assertRedirect(route('member.registration'))
            ->assertSessionHasErrors(['sponsor_id']);

        $this->assertDatabaseMissing('members', ['email' => 'new@example.com']);
    }

    public function test_sponsor_lookup_returns_database_name(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $sponsor = $this->createMember('ST100002', 'Other Sponsor', 'sponsor@example.com');
        $this->memberSession($member);

        $this->getJson(route('member.registration.check-sponsor', ['sponsor_id' => $sponsor->member_id]))
            ->assertOk()
            ->assertJson([
                'exists' => false,
                'sponsor_name' => null,
            ]);
    }

    public function test_sponsor_search_includes_all_downline_depths_but_never_an_unrelated_member(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $direct = $this->createMember('ST100002', 'Direct Sponsor', 'direct@example.com');
        $direct->update(['sponsor_id' => $member->member_id]);
        $deep = $this->createMember('ST100003', 'Deep Sponsor', 'deep@example.com');
        $deep->update(['sponsor_id' => $direct->member_id]);
        $unrelated = $this->createMember('ST100004', 'Unrelated Sponsor', 'unrelated@example.com');
        $this->memberSession($member);

        $this->getJson(route('member.registration.sponsors', ['q' => 'Deep']))
            ->assertOk()
            ->assertJsonPath('data.0.member_id', $deep->member_id)
            ->assertJsonPath('data.0.member_name', 'Deep Sponsor')
            ->assertJsonMissing(['member_id' => $unrelated->member_id]);

        $this->getJson(route('member.registration.sponsors'))
            ->assertOk()
            ->assertJsonFragment(['member_id' => $member->member_id, 'member_name' => 'Rahul Das'])
            ->assertJsonFragment(['member_id' => $direct->member_id, 'member_name' => 'Direct Sponsor'])
            ->assertJsonFragment(['member_id' => $deep->member_id, 'member_name' => 'Deep Sponsor'])
            ->assertJsonMissing(['member_id' => $unrelated->member_id]);
    }

    public function test_sponsor_search_is_paginated(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        for ($index = 2; $index <= 22; $index++) {
            $downline = $this->createMember(
                'ST'.str_pad((string) (100000 + $index), 6, '0', STR_PAD_LEFT),
                'Downline '.$index,
                'downline'.$index.'@example.com'
            );
            $downline->update(['sponsor_id' => $member->member_id]);
        }
        $this->memberSession($member);

        $this->getJson(route('member.registration.sponsors'))
            ->assertOk()
            ->assertJsonPath('total', 22)
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2)
            ->assertJsonCount(20, 'data');

        $this->getJson(route('member.registration.sponsors', ['page' => 2]))
            ->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonCount(2, 'data');
    }

    public function test_member_can_register_under_direct_or_deep_downline_member_and_registrar_is_recorded_separately(): void
    {
        Mail::fake();
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $direct = $this->createMember('ST100002', 'Direct Sponsor', 'direct@example.com');
        $direct->update(['sponsor_id' => $member->member_id]);
        $deep = $this->createMember('ST100003', 'Deep Sponsor', 'deep@example.com');
        $deep->update(['sponsor_id' => $direct->member_id]);
        $this->memberSession($member);

        foreach ([
            ['sponsor' => $direct, 'email' => 'direct-child@example.com', 'mobile' => '9876543212'],
            ['sponsor' => $deep, 'email' => 'deep-child@example.com', 'mobile' => '9876543213'],
        ] as $registration) {
            $this->post(route('member.registration.store'), [
                'member_name' => 'New Member',
                'sponsor_id' => $registration['sponsor']->member_id,
                'email' => $registration['email'],
                'mobile_no' => $registration['mobile'],
            ])->assertRedirect(route('member.registration'))
                ->assertSessionHas('registration_receipt');

            $created = Member::query()->where('email', $registration['email'])->firstOrFail();
            $this->assertSame($registration['sponsor']->member_id, $created->sponsor_id);
            $this->assertSame($member->member_id, $created->registered_by_member_id);
        }
    }

    public function test_registration_rejects_upline_sibling_and_manipulated_unrelated_sponsors(): void
    {
        $upline = $this->createMember('ST100001', 'Upline', 'upline@example.com');
        $member = $this->createMember('ST100002', 'Rahul Das', 'rahul@example.com');
        $member->update(['sponsor_id' => $upline->member_id]);
        $sibling = $this->createMember('ST100003', 'Sibling', 'sibling@example.com');
        $sibling->update(['sponsor_id' => $upline->member_id]);
        $unrelated = $this->createMember('ST100004', 'Unrelated', 'unrelated@example.com');
        $this->memberSession($member);

        foreach ([$upline, $sibling, $unrelated] as $index => $sponsor) {
            $email = 'unauthorized'.$index.'@example.com';
            $this->from(route('member.registration'))
                ->post(route('member.registration.store'), [
                    'member_name' => 'Unauthorized Member',
                    'sponsor_id' => $sponsor->member_id,
                    'email' => $email,
                    'mobile_no' => '987654321'.($index + 2),
                ])
                ->assertRedirect(route('member.registration'))
                ->assertSessionHasErrors(['sponsor_id']);

            $this->assertDatabaseMissing('members', ['email' => $email]);
        }
    }

    public function test_registration_rejects_a_circular_network_hierarchy(): void
    {
        $member = $this->createMember('ST100001', 'Rahul Das', 'rahul@example.com');
        $downline = $this->createMember('ST100002', 'Downline', 'downline@example.com');
        $downline->update(['sponsor_id' => $member->member_id]);
        $member->update(['sponsor_id' => $downline->member_id]);
        $this->memberSession($member);

        $this->from(route('member.registration'))
            ->post(route('member.registration.store'), [
                'member_name' => 'New Member',
                'sponsor_id' => $downline->member_id,
                'email' => 'circular@example.com',
                'mobile_no' => '9876543212',
            ])->assertRedirect(route('member.registration'))
            ->assertSessionHasErrors(['sponsor_id']);

        $this->assertDatabaseMissing('members', ['email' => 'circular@example.com']);
    }

    private function memberSession(Member $member): void
    {
        $this->withSession(['member_context_id' => $member->member_id]);
    }

    private function createMember(string $memberId, string $name, string $email): Member
    {
        return Member::create([
            'member_id' => $memberId,
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => $name,
            'mobile_no' => '98765'.substr(preg_replace('/\D+/', '', $memberId), -5),
            'email' => $email,
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);
    }
}
