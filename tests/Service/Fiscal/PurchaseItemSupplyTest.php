<?php

namespace ControleOnline\Entity {
    // Only what the item needs, when the API packages are not installed.
    foreach (['People', 'Product', 'InvoiceTax'] as $name) {
        if (!class_exists(__NAMESPACE__ . '\\' . $name)) {
            eval('namespace ' . __NAMESPACE__ . "; class $name {}");
        }
    }
}

namespace ControleOnline\Service {
    if (!class_exists(StatusService::class)) {
        class StatusService {}
    }
}

namespace ControleOnline\Tests\Service\Fiscal {
    use ControleOnline\Entity\InvoiceTaxItem;
    use ControleOnline\Entity\Product;
    use ControleOnline\Service\Fiscal\PurchaseItemParser;
    use ControleOnline\Service\Fiscal\PurchaseItemService;
    use ControleOnline\Service\StatusService;
    use Doctrine\ORM\EntityManagerInterface;
    use PHPUnit\Framework\TestCase;

    final class PurchaseItemSupplyTest extends TestCase
    {
        public function testSupplyHasNoProductAndConfirmingAgainChangesNothing(): void
        {
            $manager = $this->createMock(EntityManagerInterface::class);
            $manager->expects(self::once())->method('flush');
            $manager->expects(self::never())->method('persist');
            $item = (new InvoiceTaxItem())->setDescription('Cartucho de toner');

            $first = $this->service($manager)->confirm($item, null, false, false, true);
            $confirmedAt = $item->getConfirmedAt();
            $again = $this->service($manager)->confirm($item, null, false, false, true);

            self::assertSame($first, $again);
            self::assertSame(['item' => 0, 'product' => null, 'status' => 'supply', 'order' => null], $first);
            self::assertNull($item->getProduct());
            self::assertSame($confirmedAt, $item->getConfirmedAt());
        }

        public function testSupplyIsRefusedForALinkedItemOrWithAProduct(): void
        {
            $service = $this->service($this->createMock(EntityManagerInterface::class));
            foreach ([
                [(new InvoiceTaxItem())->setMatchStatus(InvoiceTaxItem::CONFIRMED), false],
                [new InvoiceTaxItem(), true],
            ] as [$item, $create]) {
                try {
                    $service->confirm($item, null, $create, false, true);
                    self::fail('Expected a refusal.');
                } catch (\InvalidArgumentException) {
                    self::assertNotSame(InvoiceTaxItem::SUPPLY, $item->getMatchStatus());
                }
            }
        }

        private function service(EntityManagerInterface $manager): PurchaseItemService
        {
            $status = (new \ReflectionClass(StatusService::class))->newInstanceWithoutConstructor();

            return new PurchaseItemService($manager, $status, new PurchaseItemParser());
        }
    }
}
