<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\PurchaseItemParser;
use PHPUnit\Framework\TestCase;

final class PurchaseItemParserTest extends TestCase
{
    public function testReadsSupplierAndItems(): void
    {
        $parsed = (new PurchaseItemParser())->parse(self::xml());

        self::assertSame(['document' => '12345678000190', 'name' => 'Fornecedor LTDA'], $parsed['supplier']);
        self::assertSame('2024-01-15 10:30:00', $parsed['issuedAt']);
        self::assertCount(2, $parsed['items']);
        $first = $parsed['items'][0];
        self::assertSame(1, $first['itemNumber']);
        self::assertSame('ABC-1', $first['supplierCode']);
        self::assertSame('7891000315507', $first['ean']);
        self::assertSame('Capacete Kapbom Preto', $first['description']);
        self::assertSame('65061000', $first['ncm']);
        self::assertSame('5102', $first['cfop']);
        self::assertSame('UN', $first['unit']);
        self::assertSame('3.0000', $first['quantity']);
        self::assertSame('20.0000000000', $first['unitPrice']);
        self::assertSame('60.00', $first['total']);
        self::assertSame('6.00', $first['discount']);
        self::assertSame('18.0000', PurchaseItemParser::unitCost($first));
        // "SEM GTIN" is not a barcode.
        self::assertNull($parsed['items'][1]['ean']);
        self::assertSame('0.00', $parsed['items'][1]['discount']);
    }

    public function testValidGtin(): void
    {
        self::assertSame('7891000315507', PurchaseItemParser::validGtin('7891000315507'));
        self::assertSame('96385074', PurchaseItemParser::validGtin('96385074'));
        self::assertNull(PurchaseItemParser::validGtin('7891000315508'));
        self::assertNull(PurchaseItemParser::validGtin('SEM GTIN'));
        self::assertNull(PurchaseItemParser::validGtin('0000000000000'));
        self::assertNull(PurchaseItemParser::validGtin(''));
    }

    public function testIssuedAt(): void
    {
        self::assertSame('2024-01-15 10:30:00', PurchaseItemParser::issuedAt('2024-01-15T10:30:00-03:00'));
        // NF-e 2.00 carries only the day.
        self::assertSame('2010-05-03 00:00:00', PurchaseItemParser::issuedAt('2010-05-03'));
        self::assertNull(PurchaseItemParser::issuedAt(''));
        self::assertNull(PurchaseItemParser::issuedAt('2024-02-31T10:00:00-03:00'));
        self::assertNull(PurchaseItemParser::issuedAt('ontem'));
    }

    public function testUnitCostWithoutQuantity(): void
    {
        self::assertNull(PurchaseItemParser::unitCost(['quantity' => '0', 'total' => '10', 'discount' => '0']));
    }

    public function testRejectsBrokenXml(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PurchaseItemParser())->parse('<nfeProc>');
    }

    private static function xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><NFe><infNFe Id="NFe35240112345678000190550010000001231000001234" versao="4.00">'
            . '<ide><nNF>123</nNF><dhEmi>2024-01-15T10:30:00-03:00</dhEmi></ide>'
            . '<emit><CNPJ>12345678000190</CNPJ><xNome>Fornecedor LTDA</xNome></emit>'
            . '<dest><CNPJ>99888777000166</CNPJ><xNome>Empresa</xNome></dest>'
            . '<det nItem="1"><prod><cProd>ABC-1</cProd><cEAN>7891000315507</cEAN><xProd>Capacete Kapbom Preto</xProd><NCM>65061000</NCM><CFOP>5102</CFOP><uCom>UN</uCom><qCom>3.0000</qCom><vUnCom>20.0000000000</vUnCom><vProd>60.00</vProd><cEANTrib>7891000315507</cEANTrib><vDesc>6.00</vDesc></prod><imposto/></det>'
            . '<det nItem="2"><prod><cProd>XYZ</cProd><cEAN>SEM GTIN</cEAN><xProd>Hub USB 4 portas</xProd><NCM>84733049</NCM><CFOP>6102</CFOP><uCom>PC</uCom><qCom>1</qCom><vUnCom>35.5</vUnCom><vProd>35.50</vProd></prod><imposto/></det>'
            . '</infNFe></NFe><protNFe><infProt><chNFe>35240112345678000190550010000001231000001234</chNFe></infProt></protNFe></nfeProc>';
    }
}
