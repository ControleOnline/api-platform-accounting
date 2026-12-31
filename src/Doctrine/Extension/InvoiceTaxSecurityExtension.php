<?php

namespace ControleOnline\Doctrine\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Controller\DownloadOrderNFAction;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\QueryBuilder;

/**
 * Invoice taxes, and their order links, follow the company scope: one of the user's companies
 * must be a party of the document.
 */
final class InvoiceTaxSecurityExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public const PARTIES = ['company', 'provider', 'client', 'issuer', 'carrier'];

    public function __construct(private readonly PeopleService $peopleService)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($queryBuilder, $resourceClass, $operation);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        $this->apply($queryBuilder, $resourceClass, $operation);
    }

    private function apply(QueryBuilder $queryBuilder, string $resourceClass, ?Operation $operation): void
    {
        if ($resourceClass !== InvoiceTax::class && $resourceClass !== OrderInvoiceTax::class) {
            return;
        }
        // The purchases listing has its own scope; the download operation is checked by InvoiceTaxDownloadAccessService.
        if ($operation?->getName() === InvoiceTax::PURCHASES_OPERATION || $operation?->getController() === DownloadOrderNFAction::class) {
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

        $alias = $resourceClass === InvoiceTax::class ? $root : 'scopedInvoiceTax';
        $condition = implode(' OR ', array_map(
            static fn (string $party): string => sprintf('IDENTITY(%s.%s) IN(:invoiceTaxCompanies)', $alias, $party),
            self::PARTIES
        ));
        if ($resourceClass === OrderInvoiceTax::class) {
            $condition = sprintf(
                'EXISTS (SELECT %1$s.id FROM %2$s %1$s WHERE %1$s = %3$s.invoiceTax AND (%4$s))',
                $alias,
                InvoiceTax::class,
                $root,
                $condition
            );
        }

        $queryBuilder
            ->andWhere($condition)
            ->setParameter('invoiceTaxCompanies', $companies);
    }
}
