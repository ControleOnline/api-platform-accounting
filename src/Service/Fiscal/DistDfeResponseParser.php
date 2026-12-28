<?php

namespace ControleOnline\Service\Fiscal;

/**
 * Reads a NFeDistribuicaoDFe answer (api-platform-accounting#66): status, NSU cursor and the unzipped documents.
 * Pure: no SEFAZ, no database.
 */
class DistDfeResponseParser
{
    /**
     * @return array{cStat:string,xMotivo:string,ultNSU:int,maxNSU:int,docs:list<array{nsu:int,schema:string,xml:string,key:?string}>}
     */
    public function parse(string $response): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($response);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new \RuntimeException('Resposta da SEFAZ ilegível.');
        }

        $text = static fn (string $tag): string => trim((string) ($dom->getElementsByTagName($tag)->item(0)?->textContent ?? ''));
        $docs = [];
        foreach ($dom->getElementsByTagName('docZip') as $node) {
            $xml = @gzdecode((string) base64_decode(trim($node->textContent), true));
            if (!is_string($xml) || $xml === '') {
                continue;
            }
            $docs[] = [
                'nsu' => (int) $node->getAttribute('NSU'),
                'schema' => (string) $node->getAttribute('schema'),
                'xml' => $xml,
                'key' => self::accessKey($xml),
            ];
        }

        return [
            'cStat' => $text('cStat'),
            'xMotivo' => $text('xMotivo'),
            'ultNSU' => (int) $text('ultNSU'),
            'maxNSU' => (int) $text('maxNSU'),
            // Event answer (manifestação): status of the event itself, inside retEvento/infEvento.
            'eventStatus' => trim((string) ($dom->getElementsByTagName('infEvento')->item(0)?->getElementsByTagName('cStat')->item(0)?->textContent ?? '')),
            'docs' => $docs,
        ];
    }

    /** procNFe = full invoice; resNFe = summary that needs the recipient's acknowledgement first. */
    public static function kind(string $schema): string
    {
        return match (true) {
            str_starts_with($schema, 'procNFe') => 'nfe',
            str_starts_with($schema, 'resNFe') => 'summary',
            default => 'event',
        };
    }

    /** CNPJ of the recipient (dest) of a full NF-e; null when there is none (e.g. a CPF). */
    public static function recipientCnpj(string $xml): ?string
    {
        if (preg_match('/<dest>.*?<CNPJ>(\d{14})<\/CNPJ>/s', $xml, $match)) {
            return $match[1];
        }

        return null;
    }

    public static function accessKey(string $xml): ?string
    {
        if (preg_match('/<chNFe>(\d{44})<\/chNFe>/', $xml, $match)) {
            return $match[1];
        }
        if (preg_match('/Id="NFe(\d{44})"/', $xml, $match)) {
            return $match[1];
        }

        return null;
    }
}
