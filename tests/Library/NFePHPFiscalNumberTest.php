<?php

namespace ControleOnlineTests\Library;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use ControleOnline\Library\NFePHP;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class NFePHPFiscalNumberTest extends TestCase
{
    public function testConfiguredNextNumberWinsWhenAheadOfIssuedNumbers(): void
    {
        $nfe = $this->service('55', ['receita-federal-nfe-serie' => '2', 'receita-federal-nfe-next-number' => '1500'], 40, $params);

        self::assertSame(1500, $nfe->nextNumber($this->provider()));
        self::assertSame(55, $params['model']);
        self::assertSame('2', $params['serie']);
    }

    public function testNeverReusesANumberAlreadyIssuedInTheSeries(): void
    {
        $nfe = $this->service('55', ['receita-federal-nfe-next-number' => '10', 'receita-federal-nfe-last-number' => '12'], 30, $params);

        self::assertSame(31, $nfe->nextNumber($this->provider()));
        self::assertSame('1', $params['serie']);
    }

    public function testNfceUsesItsOwnKeys(): void
    {
        $nfe = $this->service('65', ['receita-federal-nfce-serie' => '3', 'receita-federal-nfce-next-number' => '77', 'receita-federal-nfe-next-number' => '999'], null, $params);

        self::assertSame(77, $nfe->nextNumber($this->provider()));
        self::assertSame(65, $params['model']);
        self::assertSame('3', $params['serie']);
    }

    public function testStartsAtOneWithoutConfigOrHistory(): void
    {
        $nfe = $this->service('55', [], null, $params);

        self::assertSame(1, $nfe->nextNumber($this->provider()));
    }

    private function provider(): People
    {
        $provider = new People();
        $property = new \ReflectionProperty(People::class, 'id');
        $property->setValue($provider, 7);

        return $provider;
    }

    private function service(string $model, array $configs, ?int $maxIssued, ?array &$params): object
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($configs) {
            if (!array_key_exists($criteria['configKey'], $configs)) {
                return null;
            }
            $config = new Config();
            $config->setConfigValue($configs[$criteria['configKey']]);

            return $config;
        });

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql, array $bound) use ($maxIssued, &$params) {
            $params = $bound;

            return $maxIssued === null ? null : (string) $maxIssued;
        });

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->with(Config::class)->willReturn($repository);
        $manager->method('getConnection')->willReturn($connection);

        $service = new class($manager, $this->createMock(TokenStorageInterface::class), $this->createMock(KernelInterface::class)) extends NFePHP {
            public function nextNumber($provider): int
            {
                return $this->getLastFiscalNumber($provider);
            }

            public function useModel(string $model): void
            {
                $this->model = $model;
            }
        };
        $service->useModel($model);

        return $service;
    }
}
