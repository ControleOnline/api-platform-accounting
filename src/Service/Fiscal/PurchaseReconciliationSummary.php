<?php

namespace ControleOnline\Service\Fiscal;

/** Reconciliation state of one purchase NF-e, from the match status of its items (api-platform-accounting#68). Pure. */
final class PurchaseReconciliationSummary
{
    public const PENDING = 'pending';
    public const PARTIAL = 'partial';
    public const CONFIRMED = 'confirmed';

    /**
     * pending: nothing confirmed; partial: some; confirmed: every item has its product.
     *
     * @param list<string> $matchStatuses
     * @return array{total:int,confirmed:int,suggested:int,pending:int,status:string}
     */
    public static function of(array $matchStatuses): array
    {
        $count = array_count_values($matchStatuses);
        $total = count($matchStatuses);
        $confirmed = $count['confirmed'] ?? 0;

        return [
            'total' => $total,
            'confirmed' => $confirmed,
            'suggested' => $count['suggested'] ?? 0,
            'pending' => $count['pending'] ?? 0,
            'status' => $total > 0 && $confirmed === $total ? self::CONFIRMED : ($confirmed > 0 ? self::PARTIAL : self::PENDING),
        ];
    }
}
