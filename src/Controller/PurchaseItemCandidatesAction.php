<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Service\Fiscal\PurchaseItemService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/** GET /invoice_tax_items/{id}/candidates — products suggested for a purchase NF-e item (api-platform-accounting#68). */
final class PurchaseItemCandidatesAction
{
    public function __construct(
        private EntityManagerInterface $manager,
        private PeopleService $peopleService,
        private PurchaseItemService $items,
    ) {
    }

    public function __invoke(int $id): JsonResponse
    {
        $item = $this->manager->getRepository(InvoiceTaxItem::class)->find($id);
        if (!$item instanceof InvoiceTaxItem) {
            return new JsonResponse(['error' => 'Item não encontrado.'], 404);
        }
        if (!$item->getCompany() || !$this->peopleService->canAccessCompany($item->getCompany())) {
            return new JsonResponse(['error' => 'Sem acesso a esta empresa.'], 403);
        }

        return new JsonResponse([
            'item' => $item->getId(),
            'status' => $item->getMatchStatus(),
            'product' => $item->getProduct()?->getId(),
            'candidates' => $this->items->suggestions($item),
        ]);
    }
}
