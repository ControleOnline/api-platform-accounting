<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Order;
use ControleOnline\Service\Fiscal\DfeAutomationRules;
use ControleOnline\Service\Fiscal\PurchaseInvoiceDistributionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Integration queue handler (queueName=FiscalDfeManifestation): sends the Confirmação or the Desconhecimento da
 * Operação (api-platform-accounting#66). Throwing makes IntegrationService retry and then mark the error.
 */
class FiscalDfeManifestationService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private PurchaseInvoiceDistributionService $distribution,
    ) {
    }

    public function integrate(Integration $integration): null
    {
        $data = json_decode($integration->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $company = $integration->getPeople();
        $event = (int) ($data['event'] ?? 0);
        $key = (string) ($data['key'] ?? '');
        if (!$company || $key === '' || !in_array($event, [DfeAutomationRules::CONFIRMATION, DfeAutomationRules::UNAWARENESS], true)) {
            throw new \RuntimeException('FiscalDfeManifestation: linha sem empresa, chave ou evento.');
        }
        // A cancellation undone before the queue ran must not be declared to SEFAZ.
        if ($event === DfeAutomationRules::UNAWARENESS) {
            $order = $this->manager->getRepository(Order::class)->find((int) ($data['orderId'] ?? 0));
            if ($order instanceof Order) {
                $this->manager->refresh($order);
            }
            if (!DfeAutomationRules::isCanceled($order?->getStatus()?->getRealStatus())) {
                return null;
            }
        }
        $this->distribution->sendRecipientEvent($company, $key, $event);

        return null;
    }
}
