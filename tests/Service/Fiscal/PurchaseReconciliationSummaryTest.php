<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\PurchaseReconciliationSummary;
use PHPUnit\Framework\TestCase;

final class PurchaseReconciliationSummaryTest extends TestCase
{
    public function testCountsItemsAndStatusOfTheInvoice(): void
    {
        self::assertSame(
            ['total' => 3, 'confirmed' => 1, 'suggested' => 1, 'pending' => 1, 'supply' => 0, 'status' => 'partial'],
            PurchaseReconciliationSummary::of(['confirmed', 'suggested', 'pending'])
        );
        self::assertSame('confirmed', PurchaseReconciliationSummary::of(['confirmed', 'confirmed'])['status']);
        self::assertSame('pending', PurchaseReconciliationSummary::of(['suggested'])['status']);
        self::assertSame('pending', PurchaseReconciliationSummary::of([])['status']);
        // A supply needs no product: it counts as resolved.
        self::assertSame('confirmed', PurchaseReconciliationSummary::of(['confirmed', 'supply'])['status']);
        self::assertSame('partial', PurchaseReconciliationSummary::of(['supply', 'pending'])['status']);
    }
}
