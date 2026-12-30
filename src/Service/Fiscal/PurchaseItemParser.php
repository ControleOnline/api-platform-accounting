<?php

namespace ControleOnline\Service\Fiscal;

/**
 * Reads the items (det/prod) of a purchase NF-e (api-platform-accounting#68). Pure: no database.
 */
class PurchaseItemParser
{
    /**
     * @return array{supplier:array{document:string,name:string},issuedAt:?string,items:list<array{itemNumber:int,supplierCode:string,ean:?string,description:string,ncm:?string,cfop:?string,unit:?string,quantity:string,unitPrice:string,total:string,discount:string}>}
     */
    public function parse(string $xml): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new \RuntimeException('XML da NF-e ilegível.');
        }

        $emit = $dom->getElementsByTagName('emit')->item(0);
        $supplier = [
            'document' => self::digits(self::childText($emit, 'CNPJ') ?: self::childText($emit, 'CPF')),
            'name' => self::childText($emit, 'xNome'),
        ];

        $ide = $dom->getElementsByTagName('ide')->item(0);
        $issuedAt = self::issuedAt(self::childText($ide, 'dhEmi') ?: self::childText($ide, 'dEmi'));

        $items = [];
        foreach ($dom->getElementsByTagName('det') as $det) {
            $prod = self::child($det, 'prod');
            if (!$prod instanceof \DOMElement) {
                continue;
            }
            $items[] = [
                'itemNumber' => (int) $det->getAttribute('nItem'),
                'supplierCode' => self::childText($prod, 'cProd'),
                'ean' => self::validGtin(self::childText($prod, 'cEAN')),
                'description' => self::childText($prod, 'xProd'),
                'ncm' => self::childText($prod, 'NCM') ?: null,
                'cfop' => self::childText($prod, 'CFOP') ?: null,
                'unit' => self::childText($prod, 'uCom') ?: null,
                'quantity' => self::decimal(self::childText($prod, 'qCom'), 4),
                'unitPrice' => self::decimal(self::childText($prod, 'vUnCom'), 10),
                'total' => self::decimal(self::childText($prod, 'vProd'), 2),
                'discount' => self::decimal(self::childText($prod, 'vDesc'), 2),
            ];
        }

        return ['supplier' => $supplier, 'issuedAt' => $issuedAt, 'items' => $items];
    }

    /**
     * Issue date of the NF-e (dhEmi in 3.10/4.00, dEmi in 2.00) as "Y-m-d H:i:s" in the issuer's local time,
     * which is the date the purchase order takes (api-platform-accounting#71). Null when absent or unreadable.
     */
    public static function issuedAt(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:T(\d{2}:\d{2}:\d{2}))?/', $value, $match) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $match[1] . ' ' . ($match[2] ?? '00:00:00'));

        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $match[1] ? $date->format('Y-m-d H:i:s') : null;
    }

    /** GTIN-8/12/13/14 with a valid check digit; "SEM GTIN", zeros and bad digits give null. */
    public static function validGtin(?string $code): ?string
    {
        $code = trim((string) $code);
        if (!preg_match('/^\d{8}$|^\d{12,14}$/', $code) || ltrim($code, '0') === '') {
            return null;
        }
        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;
        foreach (array_reverse($digits) as $position => $digit) {
            $sum += $digit * ($position % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check ? $code : null;
    }

    /** Net unit cost paid: (vProd - vDesc) / qCom, 4 decimals; null without quantity. */
    public static function unitCost(array $item): ?string
    {
        $quantity = (float) ($item['quantity'] ?? 0);
        if ($quantity <= 0) {
            return null;
        }

        return number_format(((float) ($item['total'] ?? 0) - (float) ($item['discount'] ?? 0)) / $quantity, 4, '.', '');
    }

    private static function child(?\DOMNode $node, string $name): ?\DOMElement
    {
        foreach ($node?->childNodes ?? [] as $child) {
            if ($child instanceof \DOMElement && $child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    private static function childText(?\DOMNode $node, string $name): string
    {
        return trim((string) (self::child($node, $name)?->textContent ?? ''));
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    private static function decimal(string $value, int $scale): string
    {
        return number_format((float) ($value !== '' ? $value : 0), $scale, '.', '');
    }
}
