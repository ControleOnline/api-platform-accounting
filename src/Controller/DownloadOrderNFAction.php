<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\InvoiceTax;
use ControleOnline\Service\DownloadNFService;
use ControleOnline\Service\InvoiceTaxDownloadAccessService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DownloadOrderNFAction
{
    public function __invoke(InvoiceTax $data, DownloadNFService $downloadNFService, InvoiceTaxDownloadAccessService $access, Request $request)
    {
        if (!$access->canDownload($data, $request)) {
            throw new NotFoundHttpException('Not Found');
        }

        $format = $request->query->get('format', 'pdf');
        return $downloadNFService->downloadNf($data, $format);
    }
}
