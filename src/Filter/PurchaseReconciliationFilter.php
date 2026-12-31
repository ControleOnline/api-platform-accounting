<?php

namespace ControleOnline\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ControleOnline\Entity\InvoiceTaxItem;
use ControleOnline\Service\Fiscal\PurchaseReconciliationSummary;
use Doctrine\ORM\QueryBuilder;

/**
 * NF-e filters over their reconciliation items (api-platform-accounting#68):
 * matchStatus = has an item in that status; reconciliationStatus = pending | partial | confirmed (whole NF-e).
 */
final class PurchaseReconciliationFilter implements FilterInterface
{
    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $root = $queryBuilder->getRootAliases()[0] ?? null;
        if (!$root) {
            return;
        }
        $exists = function (string $condition, string|array|null $status = null) use ($queryBuilder, $queryNameGenerator, $root): string {
            $alias = $queryNameGenerator->generateJoinAlias('purchaseItem');
            $where = sprintf('%s.invoiceTax = %s', $alias, $root);
            if ($status !== null) {
                $parameter = $queryNameGenerator->generateParameterName('matchStatus');
                $where .= sprintf(is_array($status) ? ' AND %s.matchStatus %s (:%s)' : ' AND %s.matchStatus %s :%s', $alias, $condition, $parameter);
                $queryBuilder->setParameter($parameter, $status);
            }

            return sprintf('EXISTS (SELECT %s.id FROM %s %s WHERE %s)', $alias, InvoiceTaxItem::class, $alias, $where);
        };

        $matchStatus = $context['filters']['matchStatus'] ?? null;
        if (is_string($matchStatus) && $matchStatus !== '') {
            $queryBuilder->andWhere($exists('=', $matchStatus));
        }

        $status = $context['filters']['reconciliationStatus'] ?? null;
        if (!is_string($status) || $status === '') {
            return;
        }
        $resolved = [InvoiceTaxItem::CONFIRMED, InvoiceTaxItem::SUPPLY];
        match ($status) {
            PurchaseReconciliationSummary::PENDING => $queryBuilder->andWhere('NOT ' . $exists('IN', $resolved)),
            PurchaseReconciliationSummary::PARTIAL => $queryBuilder->andWhere($exists('IN', $resolved))->andWhere($exists('NOT IN', $resolved)),
            PurchaseReconciliationSummary::CONFIRMED => $queryBuilder->andWhere($exists('IN', $resolved))->andWhere('NOT ' . $exists('NOT IN', $resolved)),
            default => $queryBuilder->andWhere('1 = 0'),
        };
    }

    public function getDescription(string $resourceClass): array
    {
        $description = [];
        foreach (['matchStatus', 'reconciliationStatus'] as $property) {
            $description[$property] = ['property' => $property, 'type' => 'string', 'required' => false];
        }

        return $description;
    }
}
