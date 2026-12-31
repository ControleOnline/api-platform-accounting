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

    /** Production path: rows from the product table carry only id/name; the NCM comes from extra_data Fiscal/ncm. */
    public function testNcmLoadedFromExtraDataReachesTheBonus(): void
    {
        $rows = [['id' => '1', 'name' => 'Hub USB'], ['id' => '2', 'name' => 'Hub USB']];
        $withNcm = PurchaseItemMatchRules::withNcm($rows, [2 => '84733049']);

        self::assertNull($withNcm[0]['ncm']);
        self::assertSame('84733049', $withNcm[1]['ncm']);
        self::assertSame([2, 1], array_column(PurchaseItemMatchRules::rank('Hub USB', '8473.30.49', $withNcm), 'id'));
        // Without the extra_data lookup there is no bonus and the tie stays by id.
        self::assertSame([1, 2], array_column(PurchaseItemMatchRules::rank('Hub USB', '8473.30.49', $rows), 'id'));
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

    public function testEanConfirmsOnlyWhenItPointsToOneProduct(): void
    {
        self::assertSame(7, PurchaseItemMatchRules::uniqueEanProduct([
            ['id' => 7, 'name' => 'Capacete', 'score' => 1.0, 'source' => 'ean'],
            ['id' => 9, 'name' => 'Capacete preto', 'score' => 0.8, 'source' => 'name'],
        ]));
        self::assertNull(PurchaseItemMatchRules::uniqueEanProduct([
            ['id' => 7, 'source' => 'ean'],
            ['id' => 8, 'source' => 'ean'],
        ]));
        self::assertNull(PurchaseItemMatchRules::uniqueEanProduct([['id' => 9, 'source' => 'name']]));
        self::assertNull(PurchaseItemMatchRules::uniqueEanProduct([]));
    }

    public function testItemsMissingFromOrderUseTheLineComment(): void
    {
        $comment = PurchaseItemMatchRules::lineComment(2, 'ABC-1', 'Capacete');

        self::assertSame('NF-e item 2: ABC-1 Capacete', $comment);
        self::assertSame(2, PurchaseItemMatchRules::lineItemNumber($comment));
        self::assertNull(PurchaseItemMatchRules::lineItemNumber('frete'));
        self::assertSame([1, 3], PurchaseItemMatchRules::itemsMissingFromOrder([1, 2, 3], [$comment, null, 'outro']));
        self::assertSame([], PurchaseItemMatchRules::itemsMissingFromOrder([2], [$comment]));
        self::assertSame(255, mb_strlen(PurchaseItemMatchRules::lineComment(1, 'X', str_repeat('a', 300))));
    }

    public function testStockMovesOfAnOrderLine(): void
    {
        self::assertSame(
            [['inventory' => 3, 'delta' => 2.0]],
            PurchaseItemMatchRules::stockMoves('{"moves":[{"inventory":3,"delta":2},{"inventory":0,"delta":1}],"at":"x"}')
        );
        self::assertSame([], PurchaseItemMatchRules::stockMoves(null));
    }
}
