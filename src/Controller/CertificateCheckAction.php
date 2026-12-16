<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Service\CertificateCheckService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** GET /invoice_taxes/certificate-check?company=/people/{id}[&sefaz=0] — no secrets in the response. */
final class CertificateCheckAction
{
    public function __construct(
        private EntityManagerInterface $manager,
        private PeopleService $peopleService,
        private CertificateCheckService $checker,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (int) preg_replace('/\D+/', '', (string) ($request->query->get('company') ?? $request->query->get('people') ?? ''));
        $company = $companyId > 0 ? $this->manager->getRepository(People::class)->find($companyId) : null;
        if (!$company) {
            return new JsonResponse(['error' => 'Empresa não informada ou não encontrada.'], 400);
        }
        if (!$this->peopleService->canAccessCompany($company)) {
            return new JsonResponse(['error' => 'Sem acesso a esta empresa.'], 403);
        }

        try {
            $querySefaz = !in_array((string) $request->query->get('sefaz', '1'), ['0', 'false'], true);
            return new JsonResponse($this->checker->check($company, $querySefaz));
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'Falha ao verificar o certificado.'], 500);
        }
    }
}
