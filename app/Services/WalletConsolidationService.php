<?php

namespace App\Services;

use App\Models\Member;
use App\Models\WalletConsolidation;
use App\Models\WalletLedgerEntry;
use App\Support\WalletLedgerDirection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Moves each member's ROI column into the canonical spendable column once.
 * Activation Wallet is not touched. A second run returns the stored audit row.
 */
class WalletConsolidationService
{
    public const CONFIRM = 'consolidate-spendable-wallets';

    public function __construct(private readonly WalletLedgerPoster $ledger)
    {
    }

    public function authorized(): bool
    {
        return (bool) config('deltasupport.wallet_unification.consolidation_authorized', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $members = 0;
        $pending = 0;
        $working = '0.0000';
        $roi = '0.0000';
        $activation = '0.0000';
        $negative = 0;
        $rows = [];

        Member::query()->orderBy('id')->chunkById(200, function ($chunk) use (&$members, &$pending, &$working, &$roi, &$activation, &$negative, &$rows): void {
            foreach ($chunk as $member) {
                $members++;
                $beforeWorking = bcadd((string) ($member->working_wallet_amount ?? '0'), '0', 4);
                $beforeRoi = bcadd((string) ($member->roi_wallet_amount ?? '0'), '0', 4);
                $activationAmount = bcadd((string) ($member->activation_wallet_amount ?? '0'), '0', 4);
                $working = bcadd($working, $beforeWorking, 4);
                $roi = bcadd($roi, $beforeRoi, 4);
                $activation = bcadd($activation, $activationAmount, 4);
                $done = WalletConsolidation::query()->where('member_id', $member->member_id)->exists();
                if (! $done) {
                    $pending++;
                }
                if (bccomp($beforeWorking, '0', 4) === -1 || bccomp($beforeRoi, '0', 4) === -1) {
                    $negative++;
                }
                if (count($rows) < 500) {
                    $rows[] = [
                        'member_id' => $member->member_id,
                        'working_before' => $beforeWorking,
                        'roi_before' => $beforeRoi,
                        'unified_after' => bcadd($beforeWorking, $beforeRoi, 4),
                        'activation_amount' => $activationAmount,
                        'already_consolidated' => $done,
                        'negative' => bccomp($beforeWorking, '0', 4) === -1 || bccomp($beforeRoi, '0', 4) === -1,
                    ];
                }
            }
        });

        return [
            'mutates' => false,
            'members' => $members,
            'pending_members' => $pending,
            'working_total' => $working,
            'roi_total' => $roi,
            'unified_total' => bcadd($working, $roi, 4),
            'activation_total' => $activation,
            'negative_members' => $negative,
            'rows' => $rows,
        ];
    }

    /**
     * @return array{processed: int, skipped: int, unified_total: string}
     */
    public function consolidate(string $actor): array
    {
        if (! $this->authorized()) {
            throw new RuntimeException('Wallet consolidation is not authorized. No balance was changed.');
        }

        $processed = 0;
        $skipped = 0;
        $unified = '0.0000';

        Member::query()->orderBy('id')->select('id')->chunkById(100, function ($chunk) use ($actor, &$processed, &$skipped, &$unified): void {
            foreach ($chunk as $row) {
                $result = $this->consolidateMember((int) $row->id, $actor);
                if ($result['created']) {
                    $processed++;
                } else {
                    $skipped++;
                }
                $unified = bcadd($unified, $result['unified_after'], 4);
            }
        });

        return [
            'processed' => $processed,
            'skipped' => $skipped,
            'unified_total' => $unified,
        ];
    }

    /**
     * @return array{created: bool, unified_after: string}
     */
    public function consolidateMember(int $memberKey, string $actor): array
    {
        return DB::transaction(function () use ($memberKey, $actor): array {
            $member = Member::query()->whereKey($memberKey)->lockForUpdate()->firstOrFail();
            $existing = WalletConsolidation::query()->where('member_id', $member->member_id)->lockForUpdate()->first();
            if ($existing) {
                return [
                    'created' => false,
                    'unified_after' => bcadd((string) $existing->unified_after, '0', 4),
                ];
            }

            $working = bcadd((string) ($member->working_wallet_amount ?? '0'), '0', 4);
            $roi = bcadd((string) ($member->roi_wallet_amount ?? '0'), '0', 4);
            $activation = bcadd((string) ($member->activation_wallet_amount ?? '0'), '0', 4);
            if (bccomp($working, '0', 4) === -1 || bccomp($roi, '0', 4) === -1) {
                throw new RuntimeException('Member '.$member->member_id.' has a negative spendable balance. No balance was changed.');
            }

            $after = bcadd($working, $roi, 4);
            $member->working_wallet_amount = $after;
            $member->roi_wallet_amount = '0.0000';
            $member->save();

            $audit = WalletConsolidation::query()->create([
                'member_id' => $member->member_id,
                'working_before' => $working,
                'roi_before' => $roi,
                'unified_after' => $after,
                'activation_amount' => $activation,
                'actor' => $actor,
            ]);

            if (bccomp($roi, '0', 4) === 1 && ! WalletLedgerEntry::query()->where('idempotency_key', 'consolidate:'.$member->member_id)->exists()) {
                $this->ledger->append(
                    WalletLedgerDirection::DEBIT,
                    $member->member_id,
                    'roi',
                    $roi,
                    'CONSOLIDATE-'.$member->member_id,
                    'consolidate:'.$member->member_id,
                    'ROI balance moved into the spendable wallet. Audit '.$audit->id.'. Activation Wallet was not changed.',
                    null,
                    $roi,
                    '0.0000',
                    null,
                    $actor
                );
            }

            return ['created' => true, 'unified_after' => $after];
        });
    }
}
