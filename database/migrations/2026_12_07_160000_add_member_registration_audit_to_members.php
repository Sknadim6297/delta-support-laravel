<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('members', 'registered_by_member_id')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->string('registered_by_member_id')->nullable();
            });
        }

        if (! Schema::hasIndex('members', 'members_registered_by_member_id_index')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->index('registered_by_member_id', 'members_registered_by_member_id_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('members', 'registered_by_member_id')) {
            Schema::table('members', function (Blueprint $table): void {
                if (Schema::hasIndex('members', 'members_registered_by_member_id_index')) {
                    $table->dropIndex('members_registered_by_member_id_index');
                }
                $table->dropColumn('registered_by_member_id');
            });
        }
    }
};
