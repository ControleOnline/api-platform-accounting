<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Entity\Product;
use ControleOnline\Service\Fiscal\PurchaseItemService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * POST /invoice_tax_items/{id}/confirm {"product": "/products/12" | 12} or {"createProduct": true}, optional
 * {"received": true}. Links a purchase NF-e item to an ERP product and records the cost paid (api-platform-accounting#68).
 * {"supply": true} marks it as a company supply/expense instead: no product, no order line, no stock.
 */
final class PurchaseItemConfirmAction
{
    public function __construct(
        private EntityManagerInterface $manager,
        private PeopleService $peopleService,
        private PurchaseItemService $items,
    ) {
    }

    public function __invoke(int $id, Request $request): JsonResponse
    {
        $item = $this->manager->getRepository(InvoiceTaxItem::class)->find($id);
        if (!$item instanceof InvoiceTaxItem) {
            return new JsonResponse(['error' => 'Item não encontrado.'], 404);
        }
        if (!$item->getCompany() || !$this->peopleService->canAccessCompany($item->getCompany())) {
            return new JsonResponse(['error' => 'Sem acesso a esta empresa.'], 403);
        }

        $body = json_decode((string) $request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $productId = (int) preg_replace('/\D+/', '', (string) ($body['product'] ?? ''));
        $product = $productId > 0 ? $this->manager->getRepository(Product::class)->find($productId) : null;
        if ($productId > 0 && !$product instanceof Product) {
            return new JsonResponse(['error' => 'Produto não encontrado.'], 404);
        }

        try {
            return new JsonResponse($this->items->confirm(
                $item,
                $product,
                filter_var($body['createProduct'] ?? false, FILTER_VALIDATE_BOOLEAN),
                filter_var($body['received'] ?? false, FILTER_VALIDATE_BOOLEAN),
                filter_var($body['supply'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ));
        } catch (\InvalidArgumentException $error) {
            return new JsonResponse(['error' => $error->getMessage()], 400);
        } catch (AccessDeniedException|AccessDeniedHttpException $error) {
            return new JsonResponse(['error' => $error->getMessage()], 403);
        }
    }
}
