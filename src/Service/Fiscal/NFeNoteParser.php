<?php

namespace ControleOnline\Service\Fiscal;

/**
 * Data of a purchase NF-e that has no column of its own: freight, volumes, tax totals, installments (cobr/dup) and
 * payment methods (api-platform-accounting#68). Pure: no database.
 */
class NFeNoteParser
{
    private const TOTALS = [
        'products' => 'vProd', 'discount' => 'vDesc', 'freight' => 'vFrete', 'insurance' => 'vSeg', 'other' => 'vOutro',
        'icmsBase' => 'vBC', 'icms' => 'vICMS', 'icmsSt' => 'vST', 'ipi' => 'vIPI', 'pis' => 'vPIS',
        'cofins' => 'vCOFINS', 'total' => 'vNF',
    ];

    /**
     * @return array{
     *   freight: array{mode:?string,value:?float},
     *   volumes: list<array<string, mixed>>,
     *   totals: array<string, float>,
     *   installments: list<array{number:string,dueDate:?string,amount:float}>,
     *   payments: list<array{method:string,amount:float}>
     * }
     */
    public function parse(string $xml): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = trim($xml) !== '' && $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new \RuntimeException('XML da NF-e ilegível.');
        }

        $icms = self::first($dom, 'ICMSTot');
        $totals = [];
        foreach (self::TOTALS as $name => $tag) {
            $value = self::number(self::text($icms, $tag));
            if ($value !== null) {
                $totals[$name] = $value;
            }
        }

        $transp = self::first($dom, 'transp');
        $volumes = [];
        foreach (self::children($transp, 'vol') as $vol) {
            $volume = array_filter([
                'quantity' => self::number(self::text($vol, 'qVol')),
                'species' => self::text($vol, 'esp') ?: null,
                'brand' => self::text($vol, 'marca') ?: null,
                'numbering' => self::text($vol, 'nVol') ?: null,
                'netWeight' => self::number(self::text($vol, 'pesoL')),
                'grossWeight' => self::number(self::text($vol, 'pesoB')),
            ], static fn (mixed $value): bool => $value !== null);
            if ($volume !== []) {
                $volumes[] = $volume;
            }
        }

        $installments = [];
        foreach (self::children(self::first($dom, 'cobr'), 'dup') as $dup) {
            $amount = self::number(self::text($dup, 'vDup'));
            if ($amount === null || $amount <= 0) {
                continue;
            }
            $installments[] = [
                'number' => self::text($dup, 'nDup'),
                'dueDate' => self::date(self::text($dup, 'dVenc')),
                'amount' => $amount,
            ];
        }

        $payments = [];
        foreach ($dom->getElementsByTagName('detPag') as $payment) {
            $payments[] = [
                'method' => self::text($payment, 'tPag'),
                'amount' => self::number(self::text($payment, 'vPag')) ?? 0.0,
            ];
        }

        return [
            'freight' => [
                'mode' => self::text($transp, 'modFrete') !== '' ? self::text($transp, 'modFrete') : null,
                'value' => $totals['freight'] ?? null,
            ],
            'volumes' => $volumes,
            'totals' => $totals,
            'installments' => $installments,
            'payments' => $payments,
        ];
    }

    private static function first(\DOMDocument $dom, string $tag): ?\DOMElement
    {
        $node = $dom->getElementsByTagName($tag)->item(0);

        return $node instanceof \DOMElement ? $node : null;
    }

    /** @return list<\DOMElement> */
    private static function children(?\DOMElement $node, string $tag): array
    {
        $found = [];
        foreach ($node?->childNodes ?? [] as $child) {
            if ($child instanceof \DOMElement && $child->localName === $tag) {
                $found[] = $child;
            }
        }

        return $found;
    }

    private static function text(?\DOMElement $node, string $tag): string
    {
        return trim((string) (self::children($node, $tag)[0] ?? null)?->textContent);
    }

    private static function number(string $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private static function date(string $value): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }
}
