<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\PurchaseItemMatchRules;
use PHPUnit\Framework\TestCase;

final class PurchaseItemMatchRulesTest extends TestCase
{
    public function testRanksSimilarNamesFirstAndDropsUnrelated(): void
    {
        $ranked = PurchaseItemMatchRules::rank('CAPACETE KAPBOM PRETO TAM 58', null, [
            ['id' => 1, 'name' => 'Fone I12 Bluetooth'],
            ['id' => 2, 'name' => 'Capacete Kapbom'],
            ['id' => 3, 'name' => 'Capacete Kapbom Preto 58'],
        ]);

        self::assertSame([3, 2], array_column($ranked, 'id'));
        self::assertGreaterThan($ranked[1]['score'], $ranked[0]['score']);
    }

    public function testNcmGivesABonus(): void
    {
        $ranked = PurchaseItemMatchRules::rank('Hub USB', '8473.30.49', [
            ['id' => 1, 'name' => 'Hub USB', 'ncm' => null],
            ['id' => 2, 'name' => 'Hub USB', 'ncm' => '84733049'],
        ]);

        self::assertSame(2, $ranked[0]['id']);
    }

    public function testAccentsAndCaseAreIgnored(): void
    {
        self::assertSame(1.0, PurchaseItemMatchRules::similarity('Caixa de INSPEÇÃO', 'caixa de inspecao'));
        self::assertSame(0.0, PurchaseItemMatchRules::similarity('', 'algo'));
    }

    public function testSearchWordsSkipNumbersAndShortWords(): void
    {
        self::assertSame(['combinada', 'chave', 'jogo'], PurchaseItemMatchRules::searchWords('JOGO DE CHAVE COMBINADA 12 PC'));
    }

    public function testKeepsAtMostFiveCandidates(): void
    {
        $products = array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Espelho LED ' . $id], range(1, 9));

        self::assertCount(PurchaseItemMatchRules::MAX_CANDIDATES, PurchaseItemMatchRules::rank('Espelho LED', null, $products));
    }
}
