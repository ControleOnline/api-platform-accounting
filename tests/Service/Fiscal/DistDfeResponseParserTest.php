<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\DistDfeResponseParser;
use PHPUnit\Framework\TestCase;

/** api-platform-accounting#66: reading the NFeDistribuicaoDFe answer. */
class DistDfeResponseParserTest extends TestCase
{
    private const KEY = '35261212345678000199550010000012341000012345';

    private function answer(string $cStat, string $docs = ''): string
    {
        return '<retDistDFeInt xmlns="http://www.portalfiscal.inf.br/nfe"><cStat>' . $cStat . '</cStat><xMotivo>ok</xMotivo>'
            . '<ultNSU>000000000000012</ultNSU><maxNSU>000000000000040</maxNSU><loteDistDFeInt>' . $docs . '</loteDistDFeInt></retDistDFeInt>';
    }

    private function doc(int $nsu, string $schema, string $xml): string
    {
        return sprintf('<docZip NSU="%015d" schema="%s">%s</docZip>', $nsu, $schema, base64_encode(gzencode($xml)));
    }

    public function testUnzipsDocumentsAndReadsCursor(): void
    {
        $full = '<nfeProc><NFe><infNFe Id="NFe' . self::KEY . '"></infNFe></NFe></nfeProc>';
        $summary = '<resNFe><chNFe>' . self::KEY . '</chNFe></resNFe>';
        $result = (new DistDfeResponseParser())->parse($this->answer('138',
            $this->doc(11, 'procNFe_v4.00.xsd', $full) . $this->doc(12, 'resNFe_v1.01.xsd', $summary)));

        self::assertSame('138', $result['cStat']);
        self::assertSame(12, $result['ultNSU']);
        self::assertSame(40, $result['maxNSU']);
        self::assertCount(2, $result['docs']);
        self::assertSame($full, $result['docs'][0]['xml']);
        self::assertSame(self::KEY, $result['docs'][0]['key']);
        self::assertSame(self::KEY, $result['docs'][1]['key']);
    }

    public function testNothingNewHasNoDocuments(): void
    {
        $result = (new DistDfeResponseParser())->parse($this->answer('137'));
        self::assertSame('137', $result['cStat']);
        self::assertSame([], $result['docs']);
    }

    public function testKindOfEachSchema(): void
    {
        self::assertSame('nfe', DistDfeResponseParser::kind('procNFe_v4.00.xsd'));
        self::assertSame('summary', DistDfeResponseParser::kind('resNFe_v1.01.xsd'));
        self::assertSame('event', DistDfeResponseParser::kind('resEvento_v1.01.xsd'));
    }

    public function testUnreadableAnswerFails(): void
    {
        $this->expectException(\RuntimeException::class);
        (new DistDfeResponseParser())->parse('not xml');
    }
}
