<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\Invoice;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderInvoice;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Event\EntityChangedEvent;
use ControleOnline\Service\Fiscal\DfeAutomationRules;
use ControleOnline\Service\Fiscal\FiscalDocumentQueue;
use ControleOnline\Service\Fiscal\PurchaseInvoiceDistributionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Queues the final recipient event of a purchase NF-e (api-platform-accounting#66): Confirmação da Operação when a
 * payable of the purchase order is paid, Desconhecimento da Operação when the purchase order is canceled.
 * Nothing talks to SEFAZ here, and a failure never blocks the payment or the cancellation.
 */
class PurchaseManifestationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EntityManagerInterface $manager,
        private FiscalDocumentQueue $queue,
        private PurchaseInvoiceDistributionService $distribution,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [EntityChangedEvent::class => 'onEntityChanged'];
    }

    public function onEntityChanged(EntityChangedEvent $event): void
    {
        $entity = $event->getEntity();
        $phase = $event->getPhase();
        if (!in_array($phase, ['postPersist', 'postUpdate'], true)) {
            return;
        }
        $old = $phase === 'postUpdate' ? $event->oldEntity : null;

        try {
            if ($entity instanceof Invoice && DfeAutomationRules::becamePaid($old?->getStatus()?->getRealStatus(), $entity->getStatus()?->getRealStatus())) {
                foreach ($this->manager->getRepository(OrderInvoice::class)->findBy(['invoice' => $entity]) as $link) {
                    $this->paid($entity, $link->getOrder());
                }
            } elseif ($entity instanceof OrderInvoice && $phase === 'postPersist') {
                // Invoice born paid: its link to the order only exists now.
                $invoice = $entity->getInvoice();
                if ($invoice instanceof Invoice && DfeAutomationRules::isPaid($invoice->getStatus()?->getRealStatus())) {
                    $this->paid($invoice, $entity->getOrder());
                }
            } elseif ($entity instanceof Order && $phase === 'postUpdate'
                && DfeAutomationRules::becameCanceled($old?->getStatus()?->getRealStatus(), $entity->getStatus()?->getRealStatus())) {
                $this->canceled($entity);
            }
        } catch (\Throwable $error) {
            $this->logger?->error('NF-e manifestation not queued', ['entity' => $entity::class, 'error' => $error->getMessage()]);
        }
    }

    private function paid(Invoice $invoice, ?Order $order): void
    {
        // A receivable linked to a purchase (supplier refund) is not the payment of the purchase.
        if (!$order instanceof Order || $invoice->getReceiver()?->getId() === $order->getClient()?->getId()) {
            return;
        }
        $event = DfeAutomationRules::eventForPayment(DfeAutomationRules::isCanceled($order->getStatus()?->getRealStatus()));
        if ($event === null) {
            return;
        }
        foreach ($this->purchaseNotes($order) as $note) {
            $this->queue->addManifestation($order->getClient(), $event, (string) $note->getInvoiceKey(), (int) $order->getId());
        }
    }

    private function canceled(Order $order): void
    {
        $paid = false;
        foreach ($this->manager->getRepository(OrderInvoice::class)->findBy(['order' => $order]) as $link) {
            $paid = $paid || DfeAutomationRules::isPaid($link->getInvoice()?->getStatus()?->getRealStatus());
        }
        foreach ($this->purchaseNotes($order) as $note) {
            $key = (string) $note->getInvoiceKey();
            $event = DfeAutomationRules::eventForCancellation(
                $paid,
                $this->queue->hasManifestation($order->getClient(), DfeAutomationRules::CONFIRMATION, $key),
                $this->heldByAnotherOrder($note, $order),
            );
            if ($event !== null) {
                $this->queue->addManifestation($order->getClient(), $event, $key, (int) $order->getId());
            }
        }
    }

    /** @return list<InvoiceTax> NF-e received by the company and linked to this purchase order */
    private function purchaseNotes(Order $order): array
    {
        $company = $order->getClient();
        if ($order->getOrderType() !== Order::ORDER_TYPE_PURCHASE || !$company || !$this->distribution->hasCertificate($company)) {
            return [];
        }
        $notes = [];
        foreach ($this->manager->getRepository(OrderInvoiceTax::class)->findBy(['order' => $order]) as $link) {
            $note = $link->getInvoiceTax();
            if ($note instanceof InvoiceTax
                && $this->distribution->isPurchaseNote($company, (string) $note->getInvoiceKey(), (string) $note->getFile()?->getContent(true))) {
                $notes[] = $note;
            }
        }

        return $notes;
    }

    private function heldByAnotherOrder(InvoiceTax $note, Order $order): bool
    {
        foreach ($this->manager->getRepository(OrderInvoiceTax::class)->findBy(['invoiceTax' => $note]) as $link) {
            $other = $link->getOrder();
            if ($other instanceof Order && $other->getId() !== $order->getId()
                && $other->getOrderType() === Order::ORDER_TYPE_PURCHASE
                && !DfeAutomationRules::isCanceled($other->getStatus()?->getRealStatus())) {
                return true;
            }
        }

        return false;
    }
}
