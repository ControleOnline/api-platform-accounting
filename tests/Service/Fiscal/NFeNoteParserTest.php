<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\NFeNoteParser;
use ControleOnline\Service\Fiscal\PurchaseItemMatchRules;
use ControleOnline\Service\Imports\InvoiceTaxXmlParser;
use PHPUnit\Framework\TestCase;

/** Synthetic NF-e with fake data (api-platform-accounting#68). */
class NFeNoteParserTest extends TestCase
{
    private function xml(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/purchase-nfe.xml');
    }

    public function testReadsIssuerAndCarrierRegistration(): void
    {
        $parsed = (new InvoiceTaxXmlParser())->parseNfeXml($this->xml());

        $issuer = $parsed['provider'];
        self::assertSame('Fornecedor Ficticio LTDA', $issuer['name']);
        self::assertSame('Ficticio', $issuer['tradeName']);
        self::assertSame('111111111111', $issuer['stateRegistration']);
        self::assertSame('1130000000', $issuer['phone']);
        self::assertSame('contato@fornecedor.example', $issuer['email']);
        self::assertSame('Rua Exemplo', $issuer['address']['street']);
        self::assertSame('Sala 1', $issuer['address']['complement']);
        self::assertSame('01000000', $issuer['address']['postalCode']);
        self::assertSame('Brasil', $issuer['address']['country']);

        self::assertSame('Transportadora Ficticia', $parsed['carrier']['name']);
        self::assertSame('Avenida Teste, 10', $parsed['carrier']['address']['street']);
    }

    public function testReadsFreightVolumesTotalsAndInstallments(): void
    {
        $note = (new NFeNoteParser())->parse($this->xml());

        self::assertSame(['mode' => '0', 'value' => 15.5], $note['freight']);
        self::assertSame(
            [['quantity' => 2.0, 'species' => 'CAIXA', 'brand' => 'MARCA', 'netWeight' => 3.25, 'grossWeight' => 3.5]],
            $note['volumes']
        );
        self::assertSame(100.0, $note['totals']['products']);
        self::assertSame(18.0, $note['totals']['icms']);
        self::assertSame(5.0, $note['totals']['ipi']);
        self::assertSame(1.65, $note['totals']['pis']);
        self::assertSame(7.6, $note['totals']['cofins']);
        self::assertSame(2.0, $note['totals']['icmsSt']);
        self::assertSame(122.5, $note['totals']['total']);
        self::assertSame([
            ['number' => '001', 'dueDate' => '2026-02-10', 'amount' => 60.0],
            ['number' => '002', 'dueDate' => '2026-03-10', 'amount' => 62.5],
        ], $note['installments']);
        self::assertSame([['method' => '15', 'amount' => 122.5]], $note['payments']);
    }

    public function testUnreadableXmlIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        (new NFeNoteParser())->parse('');
    }

    public function testOnlyOpenOrEstimatedOrdersAreReceived(): void
    {
        self::assertTrue(PurchaseItemMatchRules::mustReceive('open', 'open'));
        self::assertTrue(PurchaseItemMatchRules::mustReceive('closed', 'estimated'));
        self::assertFalse(PurchaseItemMatchRules::mustReceive('closed', 'delivered'));
        self::assertFalse(PurchaseItemMatchRules::mustReceive('canceled', 'canceled'));
    }
}
