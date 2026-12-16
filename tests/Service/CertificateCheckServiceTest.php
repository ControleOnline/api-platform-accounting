<?php

namespace ControleOnlineTests\Service;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\Document;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Service\CertificateCheckService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class CertificateCheckServiceTest extends TestCase
{
    private const PASSWORD = 'segredo-123';

    public function testReportsHolderCnpjAndValidityWithoutSecrets(): void
    {
        $result = $this->service($this->pkcs12('JAGUNCOS LTDA:12345678000199'), self::PASSWORD)
            ->check($this->company('12.345.678/0001-99'), false);

        self::assertTrue($result['certificateFile']);
        self::assertTrue($result['passwordOk']);
        self::assertSame('JAGUNCOS LTDA', $result['holder']);
        self::assertSame('12345678000199', $result['cnpj']);
        self::assertTrue($result['cnpjMatchesCompany']);
        self::assertNotNull($result['validFrom']);
        self::assertNotNull($result['validTo']);
        self::assertFalse($result['expired']);
        self::assertNull($result['sefaz']);
        $encoded = (string) json_encode($result);
        self::assertStringNotContainsString(self::PASSWORD, $encoded);
        self::assertStringNotContainsString('PRIVATE KEY', $encoded);
    }

    public function testWrongPasswordIsReported(): void
    {
        $result = $this->service($this->pkcs12('JAGUNCOS LTDA:12345678000199'), 'errada')
            ->check($this->company('12345678000199'), false);

        self::assertFalse($result['passwordOk']);
        self::assertNull($result['cnpj']);
        self::assertNotEmpty($result['errors']);
    }

    public function testCnpjMismatch(): void
    {
        $result = $this->service($this->pkcs12('OUTRA EMPRESA:99999999000191'), self::PASSWORD)
            ->check($this->company('12345678000199'), false);

        self::assertTrue($result['passwordOk']);
        self::assertFalse($result['cnpjMatchesCompany']);
    }

    private function pkcs12(string $commonName): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => $commonName, 'countryName' => 'BR'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 30);
        openssl_pkcs12_export($cert, $pfx, $key, self::PASSWORD);

        return $pfx;
    }

    private function company(string $cnpj): People
    {
        $document = $this->createMock(Document::class);
        $document->method('getDocument')->willReturn($cnpj);
        $company = $this->createMock(People::class);
        $company->method('getOneDocument')->willReturn($document);
        $company->method('getId')->willReturn(7);
        $company->method('getName')->willReturn('Jagunços');
        $company->method('getAddress')->willReturn([]);

        return $company;
    }

    private function service(string $pfx, string $password): CertificateCheckService
    {
        $configs = [
            'receita-federal-certificate-file' => '/files/55',
            'receita-federal-certificate-password' => $password,
            'receita-federal-environment' => '2',
        ];
        $configRepository = $this->createMock(EntityRepository::class);
        $configRepository->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($configs) {
            if (!array_key_exists($criteria['configKey'], $configs)) {
                return null;
            }
            $config = new Config();
            $config->setConfigValue($configs[$criteria['configKey']]);

            return $config;
        });

        $file = $this->createMock(File::class);
        $file->method('getContent')->willReturn($pfx);
        $fileRepository = $this->createMock(EntityRepository::class);
        $fileRepository->method('find')->with(55)->willReturn($file);

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturnMap([
            [Config::class, $configRepository],
            [File::class, $fileRepository],
        ]);

        return new CertificateCheckService($manager, $this->createMock(TokenStorageInterface::class), $this->createMock(KernelInterface::class));
    }
}
