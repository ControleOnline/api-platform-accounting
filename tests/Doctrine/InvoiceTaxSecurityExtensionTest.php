<?php

namespace ControleOnline\Service {
    // PeopleService comes from api-platform-people, which is not installed for isolated tests.
    if (!class_exists(PeopleService::class)) {
        class PeopleService
        {
            public function getMyCompanies(): array
            {
                return [];
            }
        }
    }
}

namespace ControleOnline\Tests\Doctrine {

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ControleOnline\Controller\DownloadOrderNFAction;
use ControleOnline\Doctrine\Extension\InvoiceTaxSecurityExtension;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\OrderInvoiceTax;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

final class InvoiceTaxSecurityExtensionTest extends TestCase
{
    private array $where = [];
    private array $parameters = [];

    public function testCollectionIsRestrictedToDocumentsOfMyCompanies(): void
    {
        $this->extension([7])->applyToCollection($this->queryBuilder(), $this->names(), InvoiceTax::class, new GetCollection());

        foreach (['company', 'provider', 'client', 'issuer', 'carrier'] as $party) {
            self::assertStringContainsString("IDENTITY(o.$party) IN(:invoiceTaxCompanies)", $this->where[0]);
        }
        self::assertSame(['invoiceTaxCompanies' => [7]], $this->parameters);
    }

    public function testItemOfOrderLinkFollowsTheInvoiceTaxScope(): void
    {
        $this->extension([7])->applyToItem($this->queryBuilder(), $this->names(), OrderInvoiceTax::class, ['id' => 1], new Get());

        self::assertStringContainsString('scopedInvoiceTax = o.invoiceTax', $this->where[0]);
        self::assertStringContainsString('IDENTITY(scopedInvoiceTax.provider)', $this->where[0]);
        self::assertSame(['invoiceTaxCompanies' => [7]], $this->parameters);
    }

    public function testNothingIsListedWithoutACompany(): void
    {
        $this->extension([])->applyToItem($this->queryBuilder(), $this->names(), InvoiceTax::class, ['id' => 1], new Get());

        self::assertSame(['1 = 0'], $this->where);
    }

    public function testOperationsWithTheirOwnRuleAreLeftAlone(): void
    {
        $extension = $this->extension([7]);
        $extension->applyToCollection($this->queryBuilder(), $this->names(), InvoiceTax::class, new GetCollection(name: InvoiceTax::PURCHASES_OPERATION));
        $extension->applyToItem($this->queryBuilder(), $this->names(), InvoiceTax::class, ['id' => 1], new Get(controller: DownloadOrderNFAction::class));
        $extension->applyToCollection($this->queryBuilder(), $this->names(), \stdClass::class);

        self::assertSame([], $this->where);
    }

    private function extension(array $companyIds): InvoiceTaxSecurityExtension
    {
        $people = $this->createMock(PeopleService::class);
        $people->method('getMyCompanies')->willReturn(array_map(
            static fn (int $id): object => new class($id) {
                public function __construct(private int $id)
                {
                }

                public function getId(): int
                {
                    return $this->id;
                }
            },
            $companyIds
        ));

        return new InvoiceTaxSecurityExtension($people);
    }

    private function queryBuilder(): QueryBuilder
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('getRootAliases')->willReturn(['o']);
        $queryBuilder->method('andWhere')->willReturnCallback(function (string $where) use ($queryBuilder) {
            $this->where[] = $where;

            return $queryBuilder;
        });
        $queryBuilder->method('setParameter')->willReturnCallback(function (string $name, mixed $value) use ($queryBuilder) {
            $this->parameters[$name] = $value;

            return $queryBuilder;
        });

        return $queryBuilder;
    }

    private function names(): QueryNameGeneratorInterface
    {
        return $this->createMock(QueryNameGeneratorInterface::class);
    }
}
}
