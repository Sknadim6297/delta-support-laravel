<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'wallet_ledger_entries';

    private const COLUMN = 'idempotency_key';

    private const ORIGINAL_LENGTH = 36;

    private const TARGET_LENGTH = 128;

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        $this->assertUniqueIndexExists();
        if ($this->columnLength() >= self::TARGET_LENGTH) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->string(self::COLUMN, self::TARGET_LENGTH)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        $this->assertUniqueIndexExists();
        if ($this->columnLength() <= self::ORIGINAL_LENGTH) {
            return;
        }

        $lengthFunction = DB::connection()->getDriverName() === 'sqlite' ? 'length' : 'CHAR_LENGTH';
        if (DB::table(self::TABLE)->whereRaw($lengthFunction.'('.self::COLUMN.') > ?', [self::ORIGINAL_LENGTH])->exists()) {
            throw new RuntimeException('Cannot shrink wallet ledger idempotency keys while values exceed 36 characters.');
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->uuid(self::COLUMN)->change();
        });
    }

    private function columnLength(): int
    {
        $column = collect(Schema::getColumns(self::TABLE))->firstWhere('name', self::COLUMN);
        if (isset($column['length'])) {
            return (int) $column['length'];
        }

        $type = (string) ($column['type'] ?? '');
        if (preg_match('/\((\d+)\)/', $type, $matches) === 1) {
            return (int) $matches[1];
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            $definition = DB::selectOne(
                'SELECT sql FROM sqlite_master WHERE type = ? AND name = ?',
                ['table', self::TABLE]
            )?->sql;

            if (preg_match('/["`]?'.self::COLUMN.'["`]?\s+\w+\s*\((\d+)\)/i', (string) $definition, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    private function assertUniqueIndexExists(): void
    {
        $hasUniqueIndex = collect(Schema::getIndexes(self::TABLE))->contains(
            fn (array $index): bool => (bool) ($index['unique'] ?? false)
                && array_map('strtolower', $index['columns'] ?? []) === [self::COLUMN]
        );

        if (! $hasUniqueIndex) {
            throw new RuntimeException('Wallet ledger idempotency requires its unique index; no schema change was made.');
        }
    }
};
