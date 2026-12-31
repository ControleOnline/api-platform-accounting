<?php

namespace ControleOnline\Service\Fiscal;

/** Reconciliation state of one purchase NF-e, from the match status of its items (api-platform-accounting#68). Pure. */
final class PurchaseReconciliationSummary
{
    public const PENDING = 'pending';
    public const PARTIAL = 'partial';
    public const CONFIRMED = 'confirmed';

    /**
     * pending: nothing resolved; partial: some; confirmed: every item has its product or is a supply.
     *
     * @param list<string> $matchStatuses
     * @return array{total:int,confirmed:int,suggested:int,pending:int,supply:int,status:string}
     */
    public static function of(array $matchStatuses): array
    {
        $count = array_count_values($matchStatuses);
        $total = count($matchStatuses);
        $confirmed = $count['confirmed'] ?? 0;
        $supply = $count['supply'] ?? 0;
        $resolved = $confirmed + $supply;

        return [
            'total' => $total,
            'confirmed' => $confirmed,
            'suggested' => $count['suggested'] ?? 0,
            'pending' => $count['pending'] ?? 0,
            'supply' => $supply,
            'status' => $total > 0 && $resolved === $total ? self::CONFIRMED : ($resolved > 0 ? self::PARTIAL : self::PENDING),
        ];
    }
}
