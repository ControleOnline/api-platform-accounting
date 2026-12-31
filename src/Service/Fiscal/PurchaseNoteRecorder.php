<?php

namespace ControleOnline\Service\Fiscal;

use ControleOnline\Entity\Invoice;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoice;
use ControleOnline\Service\StatusService;
use ControleOnline\Service\WalletService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps on the purchase order what else the NF-e says (api-platform-accounting#68): freight, volumes, tax totals and
 * payment methods in orders.other_informations["nfe"], and one payable (invoice + order_invoice) per duplicata.
 * Idempotent: the data is written once and no payable is created when the order already has any invoice.
 */
class PurchaseNoteRecorder
{
    public const KEY = 'nfe';
    public const PAYMENT_TYPE_NAME = 'Boleto';

    public function __construct(
        private EntityManagerInterface $manager,
        private StatusService $statusService,
        private NFeNoteParser $parser,
        private WalletService $walletService,
    ) {
    }

    /** @return array{data:bool,payables:int} what was written (or would be, on dry run) */
    public function record(InvoiceTax $invoice, ?Order $order, bool $payables = true, bool $dryRun = false): array
    {
        $result = ['data' => false, 'payables' => 0];
        $xml = (string) $invoice->getFile()?->getContent(true);
        try {
            $note = $this->parser->parse($xml);
        } catch (\RuntimeException) {
            return $result;
        }

        $result['data'] = !$order instanceof Order
            || !isset(((array) $order->getOtherInformations(true))[self::KEY]);
        $canceled = in_array(strtolower((string) $order?->getStatus()?->getRealStatus()), ['canceled', 'cancelled'], true);
        $installments = $payables && !$canceled && !$this->hasInvoice($order) ? $note['installments'] : [];
        $result['payables'] = count($installments);
        if ($dryRun || !$order instanceof Order) {
            return $result;
        }

        if ($result['data']) {
            $order->addOtherInformations(self::KEY, $note);
        }
        if ($installments !== []) {
            $this->createPayables($invoice, $order, $installments);
        }
        $this->manager->flush();

        return $result;
    }

    private function hasInvoice(?Order $order): bool
    {
        return $order instanceof Order && $order->getId()
            && $this->manager->getRepository(OrderInvoice::class)->findOneBy(['order' => $order]) !== null;
    }

    /** @param list<array{number:string,dueDate:?string,amount:float}> $installments */
    private function createPayables(InvoiceTax $invoice, Order $order, array $installments): void
    {
        $status = $this->statusService->discoveryStatus('pending', 'waiting payment', 'invoice');
        $issuedAt = $order->getOrderDate() ?? new \DateTime();
        foreach ($installments as $index => $installment) {
            $payable = new Invoice();
            $payable->setPayer($order->getClient());
            $payable->setReceiver($order->getProvider());
            $payable->setStatus($status);
            // payment_type_id is NOT NULL: NF-e duplicatas are paid by boleto unless the user changes it.
            $payable->setPaymentType($paymentType ??= $this->walletService->discoverPaymentType($order->getClient(), [
                'paymentType' => self::PAYMENT_TYPE_NAME,
                'frequency' => 'single',
                'installments' => 'single',
            ]));
            $payable->setPrice($installment['amount']);
            $payable->setDueDate($installment['dueDate'] ? new \DateTime($installment['dueDate']) : \DateTime::createFromInterface($issuedAt));
            $payable->setPortion($index + 1);
            $payable->setInstallments(count($installments));
            // The payer is the company itself: the overdue charge notice must never be sent for a payable.
            $payable->setNotified(true);
            $payable->setDescription(sprintf('NF-e %s, duplicata %s', $invoice->getInvoiceNumber(), $installment['number'] ?: $index + 1));
            $payable->addOtherInformations('invoice_tax_id', $invoice->getId());
            $this->manager->persist($payable);

            $link = new OrderInvoice();
            $link->setOrder($order);
            $link->setInvoice($payable);
            $link->setRealPrice($installment['amount']);
            $this->manager->persist($link);
        }
    }
}
