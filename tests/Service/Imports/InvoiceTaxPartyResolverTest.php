<?php

namespace ControleOnline\Tests\Service\Imports;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Service\Imports\InvoiceTaxPartyResolver;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class InvoiceTaxPartyResolverTest extends TestCase
{
    public function testSameProviderAndCarrierPersistsOneLink(): void
    {
        $company = $this->createMock(People::class);
        $supplier = $this->createMock(People::class);
        $supplier->method('getId')->willReturn(1904);

        $pending = [];
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturnCallback(function () use (&$pending) {
            return $pending;
        });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('getUnitOfWork')->willReturn($unitOfWork);
        $em->expects($this->once())->method('persist')->willReturnCallback(function ($entity) use (&$pending) {
            $pending[] = $entity;
        });

        $resolver = new InvoiceTaxPartyResolver($em);
        $resolver->ensureLink($company, $supplier, 'provider');
        $resolver->ensureLink($company, $supplier, 'provider');

        $this->assertCount(1, $pending);
        $this->assertInstanceOf(PeopleLink::class, $pending[0]);
    }
}
