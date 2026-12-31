<?php

namespace ControleOnline\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\QueryBuilder;

/** GET /invoice_taxes/purchases: only NF-e with reconciliation items bought by one of the user's companies. */
final class PurchaseInvoiceCollectionExtension implements QueryCollectionExtensionInterface
{
    public function __construct(private readonly PeopleService $peopleService)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if ($resourceClass !== InvoiceTax::class || $operation?->getName() !== InvoiceTax::PURCHASES_OPERATION) {
            return;
        }
        $companies = array_values(array_filter(array_map(
            static fn ($company): int => (int) $company->getId(),
            $this->peopleService->getMyCompanies()
        )));
        $root = $queryBuilder->getRootAliases()[0] ?? null;
        if (!$root || $companies === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }
        $queryBuilder
            ->andWhere(sprintf('IDENTITY(%s.client) IN(:purchaseInvoiceCompanies)', $root))
            ->andWhere(sprintf('EXISTS (SELECT ownItem.id FROM %s ownItem WHERE ownItem.invoiceTax = %s)', InvoiceTaxItem::class, $root))
            ->setParameter('purchaseInvoiceCompanies', $companies);
    }
}
