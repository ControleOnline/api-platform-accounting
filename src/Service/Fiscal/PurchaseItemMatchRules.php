<?php

namespace ControleOnline\Service\Fiscal;

/**
 * Ranking of ERP products for a purchase NF-e item by name and NCM (api-platform-accounting#68, step 3).
 * Pure: the candidates come from the caller.
 */
final class PurchaseItemMatchRules
{
    public const MIN_SCORE = 0.25;
    public const MAX_CANDIDATES = 5;
    private const NCM_BONUS = 0.2;

    /**
     * @param list<array{id:int,name:string,ncm?:?string}> $products
     * @return list<array{id:int,name:string,score:float}>
     */
    public static function rank(string $description, ?string $ncm, array $products): array
    {
        $ranked = [];
        foreach ($products as $product) {
            $score = self::similarity($description, (string) $product['name']);
            if ($ncm && !empty($product['ncm']) && self::digits((string) $product['ncm']) === self::digits($ncm)) {
                $score += self::NCM_BONUS;
            }
            // Not capped at 1: the same name with the same NCM must still come first.
            $score = round($score, 3);
            if ($score >= self::MIN_SCORE) {
                $ranked[] = ['id' => (int) $product['id'], 'name' => (string) $product['name'], 'score' => $score];
            }
        }
        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $a['id']] <=> [$a['score'], $b['id']]);

        return array_slice($ranked, 0, self::MAX_CANDIDATES);
    }

    /**
     * Adds the NCM to each candidate row. The product table has no NCM column, so the caller loads it from
     * extra_data (context "Fiscal", field "ncm") and passes it here as product id => ncm.
     *
     * @param list<array{id:int|string,name:string}> $products
     * @param array<int, string> $ncmByProduct
     * @return list<array{id:int|string,name:string,ncm:?string}>
     */
    public static function withNcm(array $products, array $ncmByProduct): array
    {
        return array_map(
            static fn (array $product): array => $product + ['ncm' => $ncmByProduct[(int) $product['id']] ?? null],
            $products
        );
    }

    /**
     * Rule 2 confirms by itself only when the barcode points to exactly one product of the company
     * (api-platform-accounting#71); a barcode shared by two products stays a suggestion.
     *
     * @param list<array{id:int,source:string}> $suggestions
     */
    public static function uniqueEanProduct(array $suggestions): ?int
    {
        $ids = array_values(array_unique(array_map(
            static fn (array $s): int => (int) $s['id'],
            array_filter($suggestions, static fn (array $s): bool => ($s['source'] ?? '') === 'ean')
        )));

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** Comment written on each purchase order line, so a later sync knows which NF-e items are already in the order. */
    public static function lineComment(int $itemNumber, string $supplierCode, string $description): string
    {
        return mb_substr(sprintf('NF-e item %d: %s %s', $itemNumber, $supplierCode, $description), 0, 255);
    }

    public static function lineItemNumber(?string $comment): ?int
    {
        return preg_match('/^NF-e item (\d+):/', (string) $comment, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Confirmed NF-e items not yet in the purchase order.
     *
     * @param list<int> $confirmedItemNumbers
     * @param list<?string> $orderLineComments
     * @return list<int>
     */
    public static function itemsMissingFromOrder(array $confirmedItemNumbers, array $orderLineComments): array
    {
        $inOrder = array_filter(array_map([self::class, 'lineItemNumber'], $orderLineComments), static fn (?int $n): bool => $n !== null);

        return array_values(array_diff($confirmedItemNumbers, $inOrder));
    }

    /**
     * Balance moves recorded on an order line: {"moves":[{"inventory":1,"delta":2}]}.
     *
     * @return list<array{inventory:int,delta:float}>
     */
    public static function stockMoves(?string $marker): array
    {
        $moves = json_decode((string) $marker, true)['moves'] ?? [];
        $out = [];
        foreach (is_array($moves) ? $moves : [] as $move) {
            if ((int) ($move['inventory'] ?? 0) > 0 && (float) ($move['delta'] ?? 0) != 0.0) {
                $out[] = ['inventory' => (int) $move['inventory'], 'delta' => (float) $move['delta']];
            }
        }

        return $out;
    }

    /** Share of words in common (Dice over normalized words of 2+ characters). */
    public static function similarity(string $a, string $b): float
    {
        $wordsA = self::words($a);
        $wordsB = self::words($b);
        if ($wordsA === [] || $wordsB === []) {
            return 0.0;
        }

        return 2 * count(array_intersect($wordsA, $wordsB)) / (count($wordsA) + count($wordsB));
    }

    /** Words worth searching for in the product name (longest first). @return list<string> */
    public static function searchWords(string $description, int $limit = 3): array
    {
        $words = array_values(array_filter(self::words($description), static fn (string $word): bool => strlen($word) >= 3 && !ctype_digit($word)));
        usort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return array_slice($words, 0, $limit);
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        $text = strtolower(self::stripAccents($text));
        $words = preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => strlen($word) >= 2)));
    }

    private static function stripAccents(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    /** A NF-e purchase order not yet received (or marked as estimated) must become received; canceled stays. */
    public static function mustReceive(?string $realStatus, ?string $status): bool
    {
        $realStatus = strtolower(trim((string) $realStatus));
        if (in_array($realStatus, ['canceled', 'cancelled'], true)) {
            return false;
        }

        return $realStatus !== 'closed' || strtolower(trim((string) $status)) === 'estimated';
    }
}
