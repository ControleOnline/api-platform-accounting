<?php

namespace ControleOnline\Service\Fiscal;

/**
 * Decisions of the purchase NF-e automation (api-platform-accounting#66): what the DF-e routine does for a company
 * and which final recipient event a payment or a cancellation asks for. Pure: no SEFAZ, no database.
 */
class DfeAutomationRules
{
    public const CONFIRMATION = 210200; // Confirmação da Operação
    public const UNAWARENESS = 210220; // Desconhecimento da Operação

    /**
     * Routine mode of a company: '' = off, 'sync' = download only, 'manifest' = download and Ciência.
     * The two on/off settings win; empty falls back to the older single setting. Download is on by default with a
     * digital certificate; Ciência is a SEFAZ event and is only sent when the company asked for it.
     */
    public static function autoMode(?string $download, ?string $acknowledge, ?string $legacy, bool $hasCertificate): string
    {
        $legacy = strtolower(trim((string) $legacy));
        $enabled = self::flag($download) ?? match ($legacy) {
            'sync', 'manifest' => true,
            'off', '0' => false,
            default => $hasCertificate,
        };
        if (!$enabled) {
            return '';
        }

        return (self::flag($acknowledge) ?? $legacy === 'manifest') ? 'manifest' : 'sync';
    }

    /** True only on the change into paid; a null old status means unknown (the event record avoids a second send). */
    public static function becamePaid(?string $oldRealStatus, ?string $newRealStatus): bool
    {
        return self::isPaid($newRealStatus) && !self::isPaid($oldRealStatus);
    }

    public static function becameCanceled(?string $oldRealStatus, ?string $newRealStatus): bool
    {
        return self::isCanceled($newRealStatus) && !self::isCanceled($oldRealStatus);
    }

    public static function isPaid(?string $realStatus): bool
    {
        return in_array(strtolower(trim((string) $realStatus)), ['paid', 'closed'], true);
    }

    public static function isCanceled(?string $realStatus): bool
    {
        return in_array(strtolower(trim((string) $realStatus)), ['canceled', 'cancelled'], true);
    }

    /** Payment of a purchase: confirm, unless the purchase was canceled. */
    public static function eventForPayment(bool $orderCanceled): ?int
    {
        return $orderCanceled ? null : self::CONFIRMATION;
    }

    /**
     * Canceled purchase: unawareness, unless the company already paid or confirmed it, or the same NF-e still
     * belongs to another live purchase order (duplicate order removed).
     */
    public static function eventForCancellation(bool $paid, bool $confirmed, bool $heldByAnotherOrder): ?int
    {
        return $paid || $confirmed || $heldByAnotherOrder ? null : self::UNAWARENESS;
    }

    /** NF-e (model 55) of another issuer addressed to the company. */
    public static function isPurchaseNote(string $key, string $companyCnpj, string $xml): bool
    {
        return preg_match('/^\d{44}$/', $key) === 1
            && substr($key, 20, 2) === '55'
            && substr($key, 6, 14) !== $companyCnpj
            && DistDfeResponseParser::recipientCnpj($xml) === $companyCnpj;
    }

    /** 135/136 = registered; 573 = registered before. */
    public static function eventAccepted(?string $eventStatus): bool
    {
        return in_array((string) $eventStatus, ['135', '136', '573'], true);
    }

    /** null = not set. */
    private static function flag(?string $value): ?bool
    {
        return match (strtolower(trim((string) $value, " \t\n\r\"'"))) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }
}
