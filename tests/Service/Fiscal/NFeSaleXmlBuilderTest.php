<?php

namespace ControleOnline\Accounting\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\NFeSaleXmlBuilder;
use NFePHP\Common\Certificate;
use NFePHP\NFe\Tools;
use PHPUnit\Framework\TestCase;

/**
 * Builds a sale NF-e with fictitious data and signs it with a throwaway self-signed certificate:
 * signNFe() validates the XML against the official XSD (PL_009_V4), so a schema error fails here.
 */
final class NFeSaleXmlBuilderTest extends TestCase
{
    private function emitter(): array
    {
        return [
            'CNPJ' => '11222333000181',
            'xNome' => 'EMPRESA TESTE LTDA',
            'xFant' => 'Teste',
            'IE' => '111111111119',
            'CRT' => 1,
            'address' => [
                'xLgr' => 'Rua Teste', 'nro' => '100', 'xCpl' => '', 'xBairro' => 'Centro',
                'cMun' => '3518800', 'xMun' => 'Guarulhos', 'UF' => 'SP', 'CEP' => '07000000', 'fone' => '1133334444',
            ],
        ];
    }

    private function sale(string $destUf = 'RJ', string $payment = '03'): array
    {
        return [
            'tpAmb' => 2,
            'serie' => '8',
            'nNF' => 1,
            'natOp' => 'VENDA DE MERCADORIA',
            'dest' => [
                'xNome' => 'Comprador Teste',
                'document' => '11144477735',
                'IE' => null,
                'address' => [
                    'xLgr' => 'Rua Destino', 'nro' => 'SN', 'xCpl' => 'Ap 1', 'xBairro' => 'Bairro',
                    'cMun' => $destUf === 'SP' ? '3550308' : '3304557', 'xMun' => $destUf === 'SP' ? 'São Paulo' : 'Rio de Janeiro',
                    'UF' => $destUf, 'CEP' => '20000000',
                ],
            ],
            'items' => [
                ['cProd' => 'SKU-1', 'ean' => '7891234567895', 'xProd' => 'Produto Um', 'NCM' => '85176277', 'CFOP' => NFeSaleXmlBuilder::cfop('SP', $destUf),
                 'unit' => 'UN', 'qCom' => 2, 'vUnCom' => 50.0, 'vProd' => 100.0, 'orig' => 0, 'CSOSN' => '102', 'xPed' => '2000001'],
                ['cProd' => 'SKU-2', 'ean' => '123', 'xProd' => 'Produto Dois', 'NCM' => '39269090', 'CFOP' => NFeSaleXmlBuilder::cfop('SP', $destUf),
                 'unit' => 'UN', 'qCom' => 1, 'vUnCom' => 33.33, 'vProd' => 33.33, 'orig' => 2, 'CSOSN' => '102', 'xPed' => '2000001'],
            ],
            'freight' => 10.01,
            'other' => 1.5,
            'discount' => 0,
            'payments' => [['tPag' => $payment, 'vPag' => 144.84, 'tBand' => '02', 'cAut' => 'ABC123']],
            'intermediary' => ['CNPJ' => NFeSaleXmlBuilder::MERCADO_LIVRE_CNPJ, 'idCadIntTran' => 'LOJATESTE'],
            'infCpl' => 'Pedido Mercado Livre #2000001. DOCUMENTO EMITIDO POR ME OU EPP OPTANTE PELO SIMPLES NACIONAL.',
            'respTec' => ['CNPJ' => '11222333000181', 'xContato' => 'Controle Online', 'email' => 'suporte@example.com', 'fone' => '1133334444'],
        ];
    }

    private function tools(): Tools
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'EMPRESA TESTE LTDA:11222333000181'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 2);
        openssl_pkcs12_export($cert, $pfx, $key, 'teste');
        $config = json_encode([
            'atualizacao' => date('Y-m-d H:i:s'), 'tpAmb' => 2, 'razaosocial' => 'EMPRESA TESTE LTDA', 'cnpj' => '11222333000181',
            'siglaUF' => 'SP', 'schemes' => NFeSaleXmlBuilder::SCHEMA, 'versao' => NFeSaleXmlBuilder::VERSION,
        ]);
        $tools = new Tools($config, Certificate::readPfx($pfx, 'teste'));
        $tools->model('55');

        return $tools;
    }

    public function testInterstateCardSaleIsValidAgainstTheSchema(): void
    {
        $built = (new NFeSaleXmlBuilder())->build($this->emitter(), $this->sale());
        self::assertSame([], $built['errors']);
        self::assertSame(44, strlen($built['key']));

        $signed = $this->tools()->signNFe($built['xml']);
        self::assertStringContainsString('<Signature', $signed);
        self::assertStringContainsString('<idDest>2</idDest>', $signed);
        self::assertStringContainsString('<CFOP>6102</CFOP>', $signed);
        self::assertStringContainsString('<vNF>144.84</vNF>', $signed);
        self::assertStringContainsString('<vFrete>10.01</vFrete>', $signed);
        self::assertStringContainsString('<cEAN>SEM GTIN</cEAN>', $signed);
        self::assertStringContainsString('<tpIntegra>1</tpIntegra>', $signed);
        self::assertStringContainsString('<CNPJ>03007331000141</CNPJ><idCadIntTran>LOJATESTE</idCadIntTran>', $signed);
        self::assertStringContainsString('SEM VALOR FISCAL', $signed);
    }

    public function testInternalPixSaleIsValidAgainstTheSchema(): void
    {
        $sale = $this->sale('SP', '17');
        $built = (new NFeSaleXmlBuilder())->build($this->emitter(), $sale);
        self::assertSame([], $built['errors']);
        $signed = $this->tools()->signNFe($built['xml']);
        self::assertStringContainsString('<CFOP>5102</CFOP>', $signed);
        self::assertStringContainsString('<idDest>1</idDest>', $signed);
        self::assertStringNotContainsString('<tpIntegra>', $signed);
    }

    public function testHelpers(): void
    {
        self::assertSame([3.34, 6.67], NFeSaleXmlBuilder::apportion(10.01, [33.33, 66.67]));
        self::assertSame('7891234567895', NFeSaleXmlBuilder::gtin('7891234567895'));
        self::assertSame('SEM GTIN', NFeSaleXmlBuilder::gtin('7891234567890'));
        self::assertSame('02', NFeSaleXmlBuilder::cardBrand('master'));
        self::assertSame('06', NFeSaleXmlBuilder::cardBrand('debelo'));
        self::assertSame('17', NFeSaleXmlBuilder::paymentType('bank_transfer', 'pix'));
        self::assertSame('03', NFeSaleXmlBuilder::paymentType('credit_card', 'visa'));
        self::assertSame('6101', NFeSaleXmlBuilder::cfop('SP', 'MG', true));
    }
}
