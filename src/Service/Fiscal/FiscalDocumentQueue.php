<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\People;
use ControleOnline\Service\IntegrationService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the purchase NF-e work to the `integration` table (api-platform-accounting#66/#68/#71): nothing is
 * processed inline. IntegrationService dispatches each row to Messenger and picks the handler by queue name:
 * ControleOnline\Service\{queueName}Service::integrate().
 */
class FiscalDocumentQueue
{
    /** SEFAZ documents (procNFe / resNFe) → invoice_tax: handled by FiscalDfePurchaseService. */
    public const DOCUMENTS = 'FiscalDfePurchase';
    /** invoice_tax → items and purchase order: handled by FiscalPurchaseItemsService. */
    public const ITEMS = 'FiscalPurchaseItems';

    public function __construct(
        private EntityManagerInterface $manager,
        private IntegrationService $integrationService,
    ) {
    }

    /**
     * One row per company, document type and access key. A document already queued is not written again;
     * one that ended in error goes back to the queue.
     *
     * @param 'nfe'|'summary' $type
     * @return bool true when the document went to the queue now
     */
    public function addDocument(People $company, string $type, string $key, int $nsu, string $xml): bool
    {
        $eventId = sprintf('%d:%s:%s', $company->getId(), $type, $key !== '' ? $key : 'nsu' . $nsu);
        $existing = $this->manager->getConnection()->fetchOne(
            'SELECT id FROM integration WHERE queue_name = ? AND people_id = ? AND headers LIKE ? ORDER BY id DESC LIMIT 1',
            [self::DOCUMENTS, $company->getId(), '%"event_id":"' . $eventId . '"%']
        );
        if ($existing !== false) {
            return $this->integrationService->reopen((int) $existing);
        }
        $this->add(self::DOCUMENTS, $company, $eventId, ['type' => $type, 'key' => $key, 'nsu' => $nsu, 'xml' => $xml]);

        return true;
    }

    public function addItems(People $company, InvoiceTax $invoice): void
    {
        $this->add(self::ITEMS, $company, sprintf('%d:items:%d', $company->getId(), $invoice->getId()), [
            'invoiceTaxId' => $invoice->getId(),
            'key' => $invoice->getInvoiceKey(),
        ]);
    }

    private function add(string $queue, People $company, string $eventId, array $body): void
    {
        // Unicode stays escaped: integration.body may be a utf8 (3 bytes) column.
        $this->integrationService->addIntegrationWithHeaders(
            json_encode($body, JSON_THROW_ON_ERROR),
            $queue,
            ['webhook' => ['event_id' => $eventId, 'source' => 'sefaz-dfe']],
            null,
            null,
            $company,
        );
    }
}
