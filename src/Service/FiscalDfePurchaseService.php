<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Service\Fiscal\FiscalDocumentQueue;
use ControleOnline\Service\Imports\InvoiceTaxImportProcessor;

/**
 * Integration queue handler (queueName=FiscalDfePurchase): a SEFAZ document becomes invoice_tax and the items
 * are queued next (api-platform-accounting#66). Throwing makes IntegrationService retry and then mark the error.
 */
class FiscalDfePurchaseService
{
    public function __construct(
        private InvoiceTaxImportProcessor $importer,
        private FiscalDocumentQueue $queue,
    ) {
    }

    public function integrate(Integration $integration): ?InvoiceTax
    {
        $data = json_decode($integration->getBody(), true, 512, JSON_THROW_ON_ERROR);
        // resNFe: only the record of what SEFAZ sent; the full XML arrives after the acknowledgement.
        if (($data['type'] ?? '') === 'summary') {
            return null;
        }
        $company = $integration->getPeople();
        if (!$company || empty($data['xml'])) {
            throw new \RuntimeException('FiscalDfePurchase: linha sem empresa ou sem XML.');
        }

        // The worker is long-lived and serves every tenant: no entity cached from a previous message.
        $this->importer->reset();
        $invoice = $this->importer->importXmlContent($company, sprintf('nfe-%s.xml', $data['key'] ?: $data['nsu']), $data['xml']);
        if (!$invoice) {
            throw new \RuntimeException('FiscalDfePurchase: XML de NF-e ilegível.');
        }
        $this->queue->addItems($company, $invoice);

        return $invoice;
    }
}
