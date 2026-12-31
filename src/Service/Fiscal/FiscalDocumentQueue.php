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

    /** Final recipient events (Confirmação / Desconhecimento): handled by FiscalDfeManifestationService. */
    public const MANIFESTATIONS = 'FiscalDfeManifestation';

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

    /**
     * Access keys of the company's summaries (resNFe) that still have no full NF-e in the queue: the
     * acknowledgement failed (timeout, SEFAZ down) and the summary will not come again from the NSU cursor.
     *
     * @return list<string>
     */
    public function summaryKeysWithoutNfe(People $company, int $limit = 50): array
    {
        $prefix = $company->getId() . ':';
        $rows = $this->manager->getConnection()->fetchFirstColumn(
            'SELECT headers FROM integration WHERE queue_name = ? AND people_id = ? AND (headers LIKE ? OR headers LIKE ?) ORDER BY id DESC LIMIT 2000',
            [self::DOCUMENTS, $company->getId(), '%"event_id":"' . $prefix . 'summary:%', '%"event_id":"' . $prefix . 'nfe:%']
        );

        return self::keysWithoutNfe($rows, $limit);
    }

    /**
     * @param list<string|null> $headers
     * @return list<string>
     */
    public static function keysWithoutNfe(array $headers, int $limit = 50): array
    {
        $summaries = [];
        $full = [];
        foreach ($headers as $row) {
            if (!preg_match('/"event_id":"\\d+:(summary|nfe):(\\d{44})"/', (string) $row, $match)) {
                continue;
            }
            if ($match[1] === 'nfe') {
                $full[$match[2]] = true;
            } else {
                $summaries[$match[2]] = true;
            }
        }

        return array_slice(array_map('strval', array_keys(array_diff_key($summaries, $full))), 0, $limit);
    }

    /**
     * One row per company, event and access key: it is the record that the event was asked, so it is never sent
     * twice. A row that ended in error goes back to the queue.
     */
    public function addManifestation(People $company, int $event, string $key, int $orderId): void
    {
        $existing = $this->manifestationId($company, $event, $key);
        if ($existing !== null) {
            $this->integrationService->reopen($existing);

            return;
        }
        $this->add(self::MANIFESTATIONS, $company, self::manifestationEventId($company, $event, $key), [
            'event' => $event,
            'key' => $key,
            'orderId' => $orderId,
        ]);
    }

    public function hasManifestation(People $company, int $event, string $key): bool
    {
        return $this->manifestationId($company, $event, $key) !== null;
    }

    private function manifestationId(People $company, int $event, string $key): ?int
    {
        $id = $this->manager->getConnection()->fetchOne(
            'SELECT id FROM integration WHERE queue_name = ? AND people_id = ? AND headers LIKE ? ORDER BY id DESC LIMIT 1',
            [self::MANIFESTATIONS, $company->getId(), '%"event_id":"' . self::manifestationEventId($company, $event, $key) . '"%']
        );

        return $id === false ? null : (int) $id;
    }

    private static function manifestationEventId(People $company, int $event, string $key): string
    {
        return sprintf('%d:event:%d:%s', $company->getId(), $event, $key);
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
