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

namespace ControleOnline\Tests\Service {

use ControleOnline\Controller\DownloadOrderNFAction;
use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Entity\People;
use ControleOnline\Service\DownloadNFService;
use ControleOnline\Service\InvoiceTaxDownloadAccessService;
use ControleOnline\Service\InvoiceTaxDownloadLinkService;
use ControleOnline\Service\PeopleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class InvoiceTaxDownloadAccessTest extends TestCase
{
    public function testSignedLinkIsAcceptedWithoutAUser(): void
    {
        self::assertTrue($this->access(false)->canDownload($this->invoiceTax(5), $this->signedRequest(5)));
    }

    public function testExpiredLinkIsRefused(): void
    {
        $expired = (string) (time() - 1);
        $request = new Request(['exp' => $expired, 'token' => hash_hmac('sha256', "invoice_tax_download|5|$expired", 'secret')]);

        self::assertFalse($this->access(false)->canDownload($this->invoiceTax(5), $request));
    }

    public function testTamperedLinkIsRefused(): void
    {
        $access = $this->access(false);
        $query = $this->signedRequest(5)->query->all();

        foreach ([
            ['token' => str_repeat('0', 64)] + $query,
            ['exp' => (string) ($query['exp'] + 60)] + $query,
            ['token' => [$query['token']]] + $query,
            ['exp' => $query['exp']],
        ] as $tampered) {
            self::assertFalse($access->canDownload($this->invoiceTax(5), new Request($tampered)));
        }
        // A link only opens the document it was signed for.
        self::assertFalse($access->canDownload($this->invoiceTax(6), new Request($query)));
    }

    public function testNoLinkIsAcceptedWithoutASecret(): void
    {
        $exp = (string) (time() + 60);
        $token = hash_hmac('sha256', "invoice_tax_download|5|$exp", '');

        self::assertFalse((new InvoiceTaxDownloadLinkService(''))->isValid(5, $token, $exp));
    }

    #[DataProvider('parties')]
    public function testUserOfAPartyCompanyCanDownload(string $setter): void
    {
        $invoiceTax = $this->invoiceTax(5);
        $invoiceTax->$setter($this->people(7));

        self::assertTrue($this->access(true, [7])->canDownload($invoiceTax, new Request()));
        self::assertFalse($this->access(true, [8])->canDownload($invoiceTax, new Request()));
        self::assertFalse($this->access(false, [7])->canDownload($invoiceTax, new Request()));
    }

    public static function parties(): array
    {
        return [['setCompany'], ['setProvider'], ['setClient'], ['setIssuer'], ['setCarrier']];
    }

    public function testActionHidesTheDocumentFromOtherUsers(): void
    {
        $downloads = $this->createMock(DownloadNFService::class);
        $downloads->expects(self::never())->method('downloadNf');
        $this->expectException(NotFoundHttpException::class);

        (new DownloadOrderNFAction())($this->invoiceTax(5), $downloads, $this->access(true, [8]), new Request());
    }

    private function signedRequest(int $id): Request
    {
        $path = (new InvoiceTaxDownloadLinkService('secret'))->generatePath($this->invoiceTax($id));
        self::assertStringStartsWith("/invoice_taxes/$id/download-nf?", $path);

        return Request::create($path);
    }

    private function access(bool $authenticated, array $companyIds = []): InvoiceTaxDownloadAccessService
    {
        $storage = $this->createStub(TokenStorageInterface::class);
        if ($authenticated) {
            $token = $this->createStub(TokenInterface::class);
            $token->method('getUser')->willReturn($this->createStub(UserInterface::class));
            $storage->method('getToken')->willReturn($token);
        }
        $people = $this->createStub(PeopleService::class);
        $people->method('getMyCompanies')->willReturn(array_map($this->people(...), $companyIds));

        return new InvoiceTaxDownloadAccessService(new InvoiceTaxDownloadLinkService('secret'), $storage, $people);
    }

    private function people(int $id): People
    {
        // People comes from api-platform-people; declared on demand for isolated tests.
        if (!class_exists(People::class)) {
            eval('namespace ControleOnline\Entity; class People { private $id; public function getId() { return $this->id; } }');
        }
        $people = new People();
        (new \ReflectionProperty(People::class, 'id'))->setValue($people, $id);

        return $people;
    }

    private function invoiceTax(int $id): InvoiceTax
    {
        $invoiceTax = new InvoiceTax();
        (new \ReflectionProperty(InvoiceTax::class, 'id'))->setValue($invoiceTax, $id);

        return $invoiceTax;
    }
}
}
