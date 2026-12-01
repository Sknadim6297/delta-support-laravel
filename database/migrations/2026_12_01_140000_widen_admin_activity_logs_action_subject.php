<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive widen only. admin_activity_logs.action was VARCHAR(40) and rejected
 * client_chart_level_income_plans_corrected_future_only (53 chars).
 * SQLite does not enforce VARCHAR length; MySQL/MariaDB need an ALTER.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admin_activity_logs')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        if (Schema::hasColumn('admin_activity_logs', 'action')) {
            DB::statement('ALTER TABLE admin_activity_logs MODIFY action VARCHAR(80) NOT NULL');
        }
        if (Schema::hasColumn('admin_activity_logs', 'subject')) {
            DB::statement('ALTER TABLE admin_activity_logs MODIFY subject VARCHAR(80) NOT NULL');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('admin_activity_logs')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        if (Schema::hasColumn('admin_activity_logs', 'action')) {
            DB::statement('ALTER TABLE admin_activity_logs MODIFY action VARCHAR(40) NOT NULL');
        }
        if (Schema::hasColumn('admin_activity_logs', 'subject')) {
            DB::statement('ALTER TABLE admin_activity_logs MODIFY subject VARCHAR(40) NOT NULL');
        }
    }
};
