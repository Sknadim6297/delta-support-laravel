<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Independent 5-account phone limit, mirroring the email account policy.
 * Does not change member_id uniqueness, wallets, or authentication.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'normalized_mobile')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->string('normalized_mobile', 32)->nullable()->after('mobile_no');
            });
        }

        DB::table('members')
            ->select(['id', 'mobile_no'])
            ->orderBy('id')
            ->chunkById(500, function ($members): void {
                foreach ($members as $member) {
                    $digits = preg_replace('/\D+/', '', (string) $member->mobile_no) ?? '';
                    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
                        $digits = substr($digits, 2);
                    } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
                        $digits = substr($digits, 1);
                    }
                    DB::table('members')->where('id', $member->id)->update([
                        'normalized_mobile' => $digits === '' ? null : $digits,
                    ]);
                }
            });

        Schema::table('members', function (Blueprint $table): void {
            if (! Schema::hasIndex('members', 'members_normalized_mobile_index')) {
                $table->index('normalized_mobile', 'members_normalized_mobile_index');
            }
        });

        if (! Schema::hasTable('member_phone_account_locks')) {
            Schema::create('member_phone_account_locks', function (Blueprint $table): void {
                $table->string('normalized_mobile', 32)->primary();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_phone_account_locks');

        if (Schema::hasIndex('members', 'members_normalized_mobile_index')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->dropIndex('members_normalized_mobile_index');
            });
        }

        if (Schema::hasColumn('members', 'normalized_mobile')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->dropColumn('normalized_mobile');
            });
        }
    }
};
