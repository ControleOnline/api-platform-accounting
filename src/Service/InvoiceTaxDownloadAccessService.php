<?php

namespace ControleOnline\Service;

use ControleOnline\Doctrine\Extension\InvoiceTaxSecurityExtension;
use ControleOnline\Entity\InvoiceTax;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * A fiscal document is downloaded with a valid signed link, or by a user of a company
 * that is a party of the document.
 */
class InvoiceTaxDownloadAccessService
{
    public function __construct(
        private readonly InvoiceTaxDownloadLinkService $linkService,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly PeopleService $peopleService,
    ) {
    }

    public function canDownload(InvoiceTax $invoiceTax, Request $request): bool
    {
        if ($this->linkService->isValid((int) $invoiceTax->getId(), $request->query->all()['token'] ?? null, $request->query->all()['exp'] ?? null)) {
            return true;
        }

        if ($this->tokenStorage->getToken()?->getUser() === null) {
            return false;
        }

        $companies = array_filter(array_map(
            static fn ($company): int => (int) $company->getId(),
            $this->peopleService->getMyCompanies()
        ));

        foreach (InvoiceTaxSecurityExtension::PARTIES as $party) {
            $people = $invoiceTax->{'get' . ucfirst($party)}();
            if ($people !== null && in_array((int) $people->getId(), $companies, true)) {
                return true;
            }
        }

        return false;
    }
}
