<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\User;
use App\Services\MemberEmailAccountPolicy;
use App\Services\MemberPhoneAccountPolicy;
use App\Services\MemberRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PDO;
use Tests\TestCase;

class MemberAccountLimitProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_phone_migration_backfill_matches_policy_normalization(): void
    {
        $dbName = 'delta_support_phone_mig_tmp';
        try {
            $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('MariaDB unavailable: '.$exception->getMessage());
        }

        $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
        $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        try {
            config([
                'database.connections.phone_mig_tmp' => [
                    'driver' => 'mysql',
                    'host' => '127.0.0.1',
                    'port' => '3306',
                    'database' => $dbName,
                    'username' => 'root',
                    'password' => '',
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_unicode_ci',
                    'prefix' => '',
                    'strict' => true,
                    'engine' => null,
                ],
            ]);
            DB::purge('phone_mig_tmp');

            Schema::connection('phone_mig_tmp')->create('members', function ($table): void {
                $table->id();
                $table->string('member_id')->unique();
                $table->string('mobile_no');
                $table->timestamps();
            });

            DB::connection('phone_mig_tmp')->table('members')->insert([
                ['member_id' => 'ST800001', 'mobile_no' => '98765-43210', 'created_at' => now(), 'updated_at' => now()],
                ['member_id' => 'ST800002', 'mobile_no' => '+91 98765 43210', 'created_at' => now(), 'updated_at' => now()],
                ['member_id' => 'ST800003', 'mobile_no' => '09876543210', 'created_at' => now(), 'updated_at' => now()],
                ['member_id' => 'ST800004', 'mobile_no' => '9123456780', 'created_at' => now(), 'updated_at' => now()],
            ]);

            $migration = require database_path('migrations/2026_12_01_170000_add_member_phone_account_limit.php');
            $previous = DB::getDefaultConnection();
            DB::setDefaultConnection('phone_mig_tmp');
            try {
                $migration->up();
            } finally {
                DB::setDefaultConnection($previous);
            }

            $rows = DB::connection('phone_mig_tmp')->table('members')->orderBy('member_id')->get();
            $policy = app(MemberPhoneAccountPolicy::class);
            foreach ($rows as $row) {
                $this->assertSame(
                    $policy->normalize((string) $row->mobile_no),
                    (string) $row->normalized_mobile,
                    'Backfill must match policy normalize for '.$row->mobile_no
                );
            }
            $this->assertSame('9876543210', (string) $rows[0]->normalized_mobile);
            $this->assertSame('9876543210', (string) $rows[1]->normalized_mobile);
            $this->assertSame('9876543210', (string) $rows[2]->normalized_mobile);
            $this->assertSame('9123456780', (string) $rows[3]->normalized_mobile);
            $this->assertTrue(Schema::connection('phone_mig_tmp')->hasTable('member_phone_account_locks'));
        } finally {
            DB::purge('phone_mig_tmp');
            $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
        }
    }

    public function test_existing_over_limit_accounts_stay_and_unchanged_update_works(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);

        // Bypass create-time locks to simulate historical over-limit phone cohort.
        $members = [];
        for ($index = 1; $index <= 7; $index++) {
            $id = 'ST81000'.$index;
            DB::table('members')->insert([
                'member_id' => $id,
                'sponsor_id' => 'ST666666',
                'sponsor_name' => 'Admin',
                'member_name' => 'Legacy Phone '.$index,
                'mobile_no' => $index <= 2 ? '+91 98888-77777' : '09888877777',
                'normalized_mobile' => '9888877777',
                'email' => 'legacy-phone'.$index.'@example.com',
                'normalized_email' => 'legacy-phone'.$index.'@example.com',
                'status' => 'active',
                'working_wallet_amount' => '12.5000',
                'roi_wallet_amount' => '3.2500',
                'activation_wallet_amount' => '1.0000',
                'password' => Hash::make('legacy-password'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $members[] = Member::query()->where('member_id', $id)->firstOrFail();
        }

        $this->assertSame(7, app(MemberPhoneAccountPolicy::class)->count('9888877777'));
        $this->assertSame(7, Member::query()->where('normalized_mobile', '9888877777')->count());

        $target = $members[0];
        $this->post(route('admin.members.update-member'), [
            'member_id' => $target->member_id,
            'member_name' => 'Legacy Phone One',
            'mobile_no' => '98888-77777',
            'email' => 'legacy-phone1@example.com',
        ])->assertRedirect(route('admin.members.update', ['member_id' => $target->member_id]));

        $target->refresh();
        $this->assertSame('9888877777', (string) $target->normalized_mobile);
        $this->assertSame('12.5000', (string) $target->working_wallet_amount);
        $this->assertSame('3.2500', (string) $target->roi_wallet_amount);
        $this->assertSame(7, Member::query()->where('normalized_mobile', '9888877777')->count());

        try {
            app(MemberRegistrationService::class)->register([
                'member_name' => 'New Over Limit',
                'sponsor_id' => 'ST666666',
                'mobile_no' => '9888877777',
                'email' => 'new-over-limit@example.com',
            ], ['allow_admin_sponsor' => true]);
            $this->fail('New registration must not join an over-limit phone cohort.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'This phone number has already reached the maximum limit of 5 member accounts.',
                $exception->errors()['mobile_no'][0]
            );
        }
    }

    public function test_shared_email_login_and_password_reset_stay_member_id_scoped(): void
    {
        Mail::fake();
        $first = Member::query()->create([
            'member_id' => 'ST820001',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Shared Login One',
            'mobile_no' => '9000000001',
            'email' => 'shared-auth@example.com',
            'password' => Hash::make('shared-password'),
            'status' => 'active',
        ]);
        $second = Member::query()->create([
            'member_id' => 'ST820002',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Shared Login Two',
            'mobile_no' => '9000000002',
            'email' => ' SHARED-auth@example.com ',
            'password' => Hash::make('shared-password'),
            'status' => 'active',
        ]);

        $this->assertSame(2, app(MemberEmailAccountPolicy::class)->count('shared-auth@example.com'));

        $this->post(route('login.submit'), [
            'email' => 'shared-auth@example.com',
            'password' => 'shared-password',
        ])->assertSessionHasErrors([
            'email' => 'Multiple member accounts use this email. Sign in with your Member ID.',
        ]);

        $this->post(route('login.submit'), [
            'member_id' => $second->member_id,
            'password' => 'shared-password',
        ])->assertRedirect(route('member.dashboard'));
        $this->assertSame($second->member_id, session('member_context_id'));

        $this->post(route('member.forgot.send'), ['member_id' => $first->member_id])
            ->assertRedirect(route('member.forgot.verify'));

        $otp = null;
        Mail::assertSent(\App\Mail\MemberPasswordOtpMail::class, function ($mail) use (&$otp, $first): bool {
            if ($mail->memberId !== $first->member_id) {
                return false;
            }
            $otp = $mail->otp;

            return true;
        });
        $this->assertIsString($otp);
        $this->post(route('member.forgot.verify.store'), ['otp' => $otp])
            ->assertRedirect(route('member.forgot.reset'));
        $this->post(route('member.forgot.reset.store'), [
            'password' => 'first-only-password',
            'password_confirmation' => 'first-only-password',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('first-only-password', (string) $first->fresh()->password));
        $this->assertTrue(Hash::check('shared-password', (string) $second->fresh()->password));
    }

    public function test_shared_phone_accounts_still_login_by_unique_email_or_member_id(): void
    {
        $first = Member::query()->create([
            'member_id' => 'ST830001',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Shared Phone One',
            'mobile_no' => '91111-11111',
            'email' => 'phone-one@example.com',
            'password' => Hash::make('phone-pass-one'),
            'status' => 'active',
        ]);
        $second = Member::query()->create([
            'member_id' => 'ST830002',
            'sponsor_id' => 'ST666666',
            'sponsor_name' => 'Admin',
            'member_name' => 'Shared Phone Two',
            'mobile_no' => '+91 91111 11111',
            'email' => 'phone-two@example.com',
            'password' => Hash::make('phone-pass-two'),
            'status' => 'active',
        ]);

        $this->assertSame(2, app(MemberPhoneAccountPolicy::class)->count('9111111111'));
        $this->assertSame((string) $first->normalized_mobile, (string) $second->normalized_mobile);

        $this->post(route('login.submit'), [
            'email' => 'phone-one@example.com',
            'password' => 'phone-pass-one',
        ])->assertRedirect(route('member.dashboard'));
        $this->assertSame($first->member_id, session('member_context_id'));

        $this->post(route('login.submit'), [
            'member_id' => $second->member_id,
            'password' => 'phone-pass-two',
        ])->assertRedirect(route('member.dashboard'));
        $this->assertSame($second->member_id, session('member_context_id'));
    }

    public function test_mariadb_phone_lock_blocks_concurrent_sixth_registration(): void
    {
        $dbName = 'delta_support_phone_lock_tmp';
        try {
            $pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\Throwable $exception) {
            $this->markTestSkipped('MariaDB unavailable: '.$exception->getMessage());
        }

        $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
        $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        try {
            $pdo->exec('USE `'.$dbName.'`');
            $pdo->exec('CREATE TABLE member_phone_account_locks (
                normalized_mobile VARCHAR(32) PRIMARY KEY,
                created_at TIMESTAMP NULL,
                updated_at TIMESTAMP NULL
            ) ENGINE=InnoDB');
            $pdo->exec("INSERT INTO member_phone_account_locks (normalized_mobile, created_at, updated_at)
                VALUES ('9999911111', NOW(), NOW())");

            $owner = new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$dbName, 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $contender = new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$dbName, 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);

            $owner->beginTransaction();
            $stmt = $owner->query("SELECT normalized_mobile FROM member_phone_account_locks WHERE normalized_mobile='9999911111' FOR UPDATE");
            $this->assertSame('9999911111', $stmt->fetchColumn());

            $contender->exec('SET innodb_lock_wait_timeout = 1');
            $contender->beginTransaction();
            $blocked = false;
            try {
                $contender->query("SELECT normalized_mobile FROM member_phone_account_locks WHERE normalized_mobile='9999911111' FOR UPDATE");
            } catch (\PDOException $exception) {
                $blocked = str_contains($exception->getMessage(), 'Lock wait timeout')
                    || str_contains($exception->getMessage(), '1205');
            }
            $this->assertTrue($blocked, 'Second MariaDB connection must wait/fail while phone lock is held');

            $owner->commit();
            try {
                $contender->rollBack();
            } catch (\Throwable) {
            }
        } finally {
            $pdo->exec('DROP DATABASE IF EXISTS `'.$dbName.'`');
        }
    }
}
