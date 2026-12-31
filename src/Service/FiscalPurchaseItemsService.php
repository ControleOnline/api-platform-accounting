<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Service\Fiscal\PurchaseItemService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Integration queue handler (queueName=FiscalPurchaseItems): items, reconciliation and purchase order of an
 * imported purchase NF-e (api-platform-accounting#68/#71).
 */
class FiscalPurchaseItemsService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private PurchaseItemService $items,
    ) {
    }

    /** @return array{items:int,confirmed:int,suggested:int,pending:int,order:?int} */
    public function integrate(Integration $integration): array
    {
        $data = json_decode($integration->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $invoice = $this->manager->getRepository(InvoiceTax::class)->find((int) ($data['invoiceTaxId'] ?? 0));
        if (!$invoice || $invoice->getCompany()?->getId() !== $integration->getPeople()?->getId()) {
            throw new \RuntimeException('FiscalPurchaseItems: NF-e não encontrada para a empresa.');
        }

        return $this->items->syncInvoice($invoice);
    }
}
