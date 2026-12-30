<?php

namespace ControleOnline\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\QueryBuilder;

/** Purchase NF-e items are only visible to people of the company that bought (api-platform-accounting#68). */
final class InvoiceTaxItemSecurityExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(private readonly PeopleService $peopleService)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($queryBuilder, $resourceClass);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($queryBuilder, $resourceClass);
    }

    private function apply(QueryBuilder $queryBuilder, string $resourceClass): void
    {
        if ($resourceClass !== InvoiceTaxItem::class) {
            return;
        }
        $companies = array_values(array_filter(array_map(
            static fn ($company): int => (int) $company->getId(),
            $this->peopleService->getMyCompanies()
        )));
        $rootAlias = $queryBuilder->getRootAliases()[0] ?? null;
        if (!$rootAlias || $companies === []) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }
        $queryBuilder
            ->andWhere(sprintf('IDENTITY(%s.company) IN(:invoiceTaxItemCompanies)', $rootAlias))
            ->setParameter('invoiceTaxItemCompanies', $companies);
    }
}
