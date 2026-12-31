<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Entity\People;
use ControleOnline\Service\Imports\InvoiceTaxPartyResolver;
use ControleOnline\Service\Imports\InvoiceTaxXmlParser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fixes the purchase NF-e already imported (api-platform-accounting#68) from the stored XML: order status and parties,
 * issuer/carrier registration, extra data and payables. Idempotent.
 */
class PurchaseInvoiceFixService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private InvoiceTaxXmlParser $parser,
        private InvoiceTaxPartyResolver $parties,
        private PurchaseItemService $items,
        private PurchaseNoteRecorder $notes,
    ) {
    }

    /** @return array<string, int> counters only */
    public function fix(InvoiceTax $invoice, People $company, bool $dryRun, bool $payables): array
    {
        $parsed = $this->parser->parseNfeXml((string) $invoice->getFile()?->getContent(true));
        if (!$parsed || empty($parsed['provider'])) {
            return ['unreadable' => 1];
        }
        $issuer = $this->parties->findParty($parsed['provider']);
        $recipient = $this->parties->findParty($parsed['client'] ?? null);
        // Sales and notes issued by the company itself are not purchases.
        if ($issuer?->getId() === $company->getId() || $recipient?->getId() !== $company->getId()) {
            return ['not_purchase' => 1];
        }

        $report = ['purchases' => 1];
        if (!$issuer instanceof People) {
            $report['people_created'] = 1;
            $issuer = $dryRun ? null : $this->parties->resolveParty($parsed['provider']);
        }
        $carrier = $this->parties->findParty($parsed['carrier'] ?? null);
        if (!$carrier instanceof People && !empty($parsed['carrier'])) {
            $report['people_created'] = ($report['people_created'] ?? 0) + 1;
            $carrier = $dryRun ? null : $this->parties->resolveParty($parsed['carrier']);
        }

        foreach ([[$issuer, $parsed['provider']], [$carrier, $parsed['carrier'] ?? null]] as [$people, $data]) {
            if ($people?->getId() === $company->getId()) {
                continue;
            }
            $filled = count($this->parties->completeRegistration($people, $data, $dryRun));
            $report['registration_fields'] = ($report['registration_fields'] ?? 0) + $filled;
        }

        $wrongIssuer = !$issuer || $invoice->getProvider() !== $issuer || $invoice->getIssuer() !== $issuer;
        $wrongCarrier = $carrier && $invoice->getCarrier() !== $carrier;
        if ($wrongIssuer || $wrongCarrier || $invoice->getClient() !== $company) {
            $report['invoice_parties_fixed'] = 1;
        }
        if (!$dryRun) {
            $this->fixInvoiceParties($invoice, $company, $issuer, $carrier, $parsed, $wrongIssuer, $wrongCarrier);
        }

        $order = $this->items->purchaseOrderOf($invoice);
        if (!$order instanceof Order) {
            $report['without_order'] = 1;

            return $report;
        }
        if (PurchaseItemMatchRules::mustReceive($order->getStatus()?->getRealStatus(), $order->getStatus()?->getStatus())) {
            $report['order_status_fixed'] = 1;
            $dryRun || $order->setStatus($this->items->receivedStatus());
        }
        if (!$issuer || $order->getProvider() !== $issuer || $order->getClient() !== $company || $order->getPayer() !== $company) {
            $report['order_parties_fixed'] = 1;
            if (!$dryRun) {
                $order->setProvider($issuer);
                $order->setClient($company);
                $order->setPayer($company);
                foreach ($this->manager->getRepository(OrderInvoiceTax::class)->findBy(['invoiceTax' => $invoice, 'order' => $order]) as $link) {
                    $link->setIssuer($issuer);
                }
            }
        }
        if (!$dryRun) {
            $this->manager->flush();
        }

        $recorded = $this->notes->record($invoice, $order, $payables, $dryRun);
        $report['extra_data_added'] = (int) $recorded['data'];
        $report['payables_created'] = $recorded['payables'];

        return $report;
    }

    private function fixInvoiceParties(InvoiceTax $invoice, People $company, People $issuer, ?People $carrier, array $parsed, bool $wrongIssuer, bool $wrongCarrier): void
    {
        $invoice->setClient($company);
        if ($wrongIssuer) {
            $invoice->setProvider($issuer);
            $invoice->setIssuer($issuer);
            $invoice->setProviderAddress(null);
            foreach ($this->manager->getRepository(InvoiceTaxItem::class)->findBy(['invoiceTax' => $invoice]) as $item) {
                $item->setSupplier($issuer);
            }
        }
        if ($wrongCarrier) {
            $invoice->setCarrier($carrier);
            $invoice->setCarrierAddress(null);
        }
        if (!$invoice->getProviderAddress()) {
            $invoice->setProviderAddress($this->parties->resolvePartyAddress($issuer, $parsed['provider']));
        }
        $this->parties->ensureLink($company, $issuer, 'provider');
        $this->parties->ensureLink($company, $carrier, 'provider');
        $this->manager->flush();
    }
}
