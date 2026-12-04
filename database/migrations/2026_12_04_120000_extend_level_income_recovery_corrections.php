<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ACCRUALS = 'package_level_accruals';

    private const BASE_INDEX = 'package_level_purchase_member_date_unique';

    private const CLASSIFIED_INDEX = 'package_level_purchase_member_date_type_unique';

    private const OBSOLETE_NON_UNIQUE_INDEX = 'package_level_purchase_member_date_idx';

    private const REFERENCE_INDEX = 'package_level_accruals_reference_unique';

    private const IDEMPOTENCY_INDEX = 'package_level_accruals_idempotency_key_unique';

    public function up(): void
    {
        $this->addCorrectionColumns();

        if (! Schema::hasTable(self::ACCRUALS)) {
            return;
        }

        $this->assertUniqueIndex(self::REFERENCE_INDEX);
        $this->assertUniqueIndex(self::IDEMPOTENCY_INDEX);
        $this->assertNoDuplicateAccrualTypes();

        if (! Schema::hasColumn(self::ACCRUALS, 'accrual_type')) {
            Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                $table->enum('accrual_type', ['base', 'recovery_adjustment'])->default('base');
            });
        }

        DB::table(self::ACCRUALS)
            ->where('accrual_type', 'base')
            ->where(function ($query): void {
                $query->where('reference', 'like', 'PLVL-REM-%')
                    ->orWhere('reference', 'like', 'PLVL-PREM-%');
            })
            ->update(['accrual_type' => 'recovery_adjustment']);

        $this->assertNoDuplicateAccrualTypes();

        if (! Schema::hasIndex(self::ACCRUALS, self::CLASSIFIED_INDEX, 'unique')) {
            Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                $table->unique(
                    ['package_purchase_id', 'member_id', 'business_date', 'accrual_type'],
                    self::CLASSIFIED_INDEX
                );
            });
        }

        // Add the covering unique key before dropping the legacy key. Both keys
        // protect normal accruals if MariaDB interrupts this migration between DDL statements.
        if (Schema::hasIndex(self::ACCRUALS, self::BASE_INDEX, 'unique')) {
            Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                $table->dropUnique(self::BASE_INDEX);
            });
        }

        if (Schema::hasIndex(self::ACCRUALS, self::OBSOLETE_NON_UNIQUE_INDEX)) {
            Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                $table->dropIndex(self::OBSOLETE_NON_UNIQUE_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('package_level_income_entitlement_corrections')
            && Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')
            && DB::table('package_level_income_entitlement_corrections')
                ->where('recovery_class', 'retroactive_policy')
                ->exists()) {
            throw new \RuntimeException(
                'Cannot roll back global Level Income recovery schema while retroactive entitlement corrections exist.'
            );
        }

        if (Schema::hasTable(self::ACCRUALS)) {
            $hasRecoveryRows = Schema::hasColumn(self::ACCRUALS, 'accrual_type')
                && DB::table(self::ACCRUALS)->where('accrual_type', 'recovery_adjustment')->exists();
            $hasRecoveryReferences = DB::table(self::ACCRUALS)
                ->where(function ($query): void {
                    $query->where('reference', 'like', 'PLVL-REM-%')
                        ->orWhere('reference', 'like', 'PLVL-PREM-%');
                })
                ->exists();
            if ($hasRecoveryRows || $hasRecoveryReferences) {
                throw new \RuntimeException(
                    'Cannot roll back global Level Income recovery schema while recovery accruals exist.'
                );
            }

            $this->assertNoDuplicatePurchaseMemberDates();

            if (! Schema::hasIndex(self::ACCRUALS, self::BASE_INDEX, 'unique')) {
                Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                    $table->unique(
                        ['package_purchase_id', 'member_id', 'business_date'],
                        self::BASE_INDEX
                    );
                });
            }

            if (Schema::hasIndex(self::ACCRUALS, self::CLASSIFIED_INDEX, 'unique')) {
                Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                    $table->dropUnique(self::CLASSIFIED_INDEX);
                });
            }

            if (Schema::hasColumn(self::ACCRUALS, 'accrual_type')) {
                Schema::table(self::ACCRUALS, function (Blueprint $table): void {
                    $table->dropColumn('accrual_type');
                });
            }
        }

        if (Schema::hasTable('package_level_income_entitlement_corrections')) {
            Schema::table('package_level_income_entitlement_corrections', function (Blueprint $table): void {
                if (Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
                    $table->dropColumn('recovery_class');
                }
                if (Schema::hasColumn('package_level_income_entitlement_corrections', 'effective_first_accrual_date')) {
                    $table->dropColumn('effective_first_accrual_date');
                }
            });
        }
    }

    private function addCorrectionColumns(): void
    {
        if (! Schema::hasTable('package_level_income_entitlement_corrections')) {
            return;
        }

        Schema::table('package_level_income_entitlement_corrections', function (Blueprint $table): void {
            if (! Schema::hasColumn('package_level_income_entitlement_corrections', 'effective_first_accrual_date')) {
                $table->date('effective_first_accrual_date')->nullable();
            }
            if (! Schema::hasColumn('package_level_income_entitlement_corrections', 'recovery_class')) {
                $table->string('recovery_class', 40)->default('originally_authorized');
            }
        });
    }

    private function assertUniqueIndex(string $index): void
    {
        if (! Schema::hasIndex(self::ACCRUALS, $index, 'unique')) {
            throw new \RuntimeException(
                'Required unique index '.$index.' is missing from '.self::ACCRUALS.'. No index was changed.'
            );
        }
    }

    private function assertNoDuplicateAccrualTypes(): void
    {
        $columns = ['package_purchase_id', 'member_id', 'business_date'];
        if (Schema::hasColumn(self::ACCRUALS, 'accrual_type')) {
            $columns[] = 'accrual_type';
            $query = DB::table(self::ACCRUALS)
                ->select($columns)
                ->groupBy($columns);
        } else {
            $inferredType = "CASE WHEN reference LIKE 'PLVL-REM-%' OR reference LIKE 'PLVL-PREM-%' THEN 'recovery_adjustment' ELSE 'base' END";
            $classified = DB::table(self::ACCRUALS)
                ->select($columns)
                ->selectRaw($inferredType.' AS inferred_accrual_type');
            $columns[] = 'inferred_accrual_type';
            $query = DB::query()
                ->fromSub($classified, 'classified_level_accruals')
                ->select($columns)
                ->groupBy($columns);
        }

        if ($query->havingRaw('COUNT(*) > 1')->exists()) {
            throw new \RuntimeException(
                'Duplicate Level Income accrual keys exist. The unique accrual index was not changed.'
            );
        }
    }

    private function assertNoDuplicatePurchaseMemberDates(): void
    {
        if (DB::table(self::ACCRUALS)
            ->select(['package_purchase_id', 'member_id', 'business_date'])
            ->groupBy(['package_purchase_id', 'member_id', 'business_date'])
            ->havingRaw('COUNT(*) > 1')
            ->exists()) {
            throw new \RuntimeException(
                'Multiple Level Income accrual rows exist for a purchase, member, and business date. The legacy unique index was not restored.'
            );
        }
    }
};
