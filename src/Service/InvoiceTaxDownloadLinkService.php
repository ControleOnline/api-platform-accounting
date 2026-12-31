<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\InvoiceTax;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signed, expiring download links for fiscal documents, meant to be shared with customers
 * (e-mail, messages, order pages). Always build those links through this service.
 */
class InvoiceTaxDownloadLinkService
{
    public const DEFAULT_TTL = 604800; // 7 days

    public function __construct(#[Autowire('%kernel.secret%')] private readonly string $secret)
    {
    }

    /** Returns the path and query string; the caller prefixes the API base URL. */
    public function generatePath(InvoiceTax $invoiceTax, string $format = 'pdf', int $ttl = self::DEFAULT_TTL): string
    {
        $id = (int) $invoiceTax->getId();
        if ($id <= 0 || $ttl <= 0 || $this->secret === '') {
            throw new \LogicException('A download link needs a saved document, a positive lifetime and the application secret.');
        }

        $expiresAt = time() + $ttl;

        return sprintf('/invoice_taxes/%d/download-nf?%s', $id, http_build_query([
            'format' => $format,
            'exp' => $expiresAt,
            'token' => $this->sign($id, $expiresAt),
        ], '', '&'));
    }

    public function isValid(int $id, mixed $token, mixed $expiresAt): bool
    {
        if ($this->secret === '' || !is_string($token) || !is_string($expiresAt) || !ctype_digit($expiresAt)) {
            return false;
        }

        return hash_equals($this->sign($id, (int) $expiresAt), $token) && (int) $expiresAt >= time();
    }

    private function sign(int $id, int $expiresAt): string
    {
        return hash_hmac('sha256', sprintf('invoice_tax_download|%d|%d', $id, $expiresAt), $this->secret);
    }
}
