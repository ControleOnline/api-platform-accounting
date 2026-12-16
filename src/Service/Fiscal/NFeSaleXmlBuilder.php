<?php

namespace ControleOnline\Service\Fiscal;

use NFePHP\NFe\Make;

/**
 * Builds the unsigned XML of a sale NF-e (model 55, layout 4.00) from plain arrays.
 * Pure: no database, no certificate, no network. NFeSaleEmissionService fills the arrays,
 * signs and transmits.
 *
 * $emit: CNPJ, xNome, xFant, IE, CRT, address{xLgr,nro,xCpl,xBairro,cMun,xMun,UF,CEP,fone}
 * $sale: tpAmb, serie, nNF, dhEmi, natOp, cUF, cMunFG, dest{...}, items[], freight, other, discount,
 *        payments[], intermediary{CNPJ,idCadIntTran}, infCpl, respTec{CNPJ,xContato,email,fone}
 */
final class NFeSaleXmlBuilder
{
    public const SCHEMA = 'PL_009_V4';
    public const VERSION = '4.00';
    /** Mercado Livre (intermediador da operação, NT 2020.006). */
    public const MERCADO_LIVRE_CNPJ = '03007331000141';

    private const UF_CODES = [
        'RO' => 11, 'AC' => 12, 'AM' => 13, 'RR' => 14, 'PA' => 15, 'AP' => 16, 'TO' => 17,
        'MA' => 21, 'PI' => 22, 'CE' => 23, 'RN' => 24, 'PB' => 25, 'PE' => 26, 'AL' => 27, 'SE' => 28, 'BA' => 29,
        'MG' => 31, 'ES' => 32, 'RJ' => 33, 'SP' => 35, 'PR' => 41, 'SC' => 42, 'RS' => 43,
        'MS' => 50, 'MT' => 51, 'GO' => 52, 'DF' => 53,
    ];

    public static function ufCode(string $uf): int
    {
        $uf = strtoupper(trim($uf));
        if (!isset(self::UF_CODES[$uf])) {
            throw new \InvalidArgumentException(sprintf('UF inválida: "%s".', $uf));
        }

        return self::UF_CODES[$uf];
    }

    /** CFOP of a resale: 5102 inside the emitter's state, 6102 to another state (5101/6101 for own production). */
    public static function cfop(string $emitUf, string $destUf, bool $ownProduction = false, ?string $internal = null, ?string $interstate = null): string
    {
        $same = strtoupper(trim($emitUf)) === strtoupper(trim($destUf));
        if ($same) {
            return $internal ?: ($ownProduction ? '5101' : '5102');
        }

        return $interstate ?: ($ownProduction ? '6101' : '6102');
    }

    /**
     * Splits $total over the items proportionally to their vProd (last item takes the rounding rest).
     *
     * @param list<float> $weights
     * @return list<float>
     */
    public static function apportion(float $total, array $weights): array
    {
        $total = round($total, 2);
        $count = count($weights);
        if ($count === 0) {
            return [];
        }
        $sum = array_sum($weights);
        $shares = [];
        $used = 0.0;
        foreach (array_values($weights) as $index => $weight) {
            if ($index === $count - 1) {
                $shares[] = round($total - $used, 2);
                break;
            }
            $share = $sum > 0 ? round($total * $weight / $sum, 2) : round($total / $count, 2);
            $shares[] = $share;
            $used += $share;
        }

        return $shares;
    }

    /** Valid GTIN-8/12/13/14 (check digit), otherwise "SEM GTIN". */
    public static function gtin(?string $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';
        if (!in_array(strlen($digits), [8, 12, 13, 14], true)) {
            return 'SEM GTIN';
        }
        $body = substr($digits, 0, -1);
        $sum = 0;
        $weight = 3;
        for ($i = strlen($body) - 1; $i >= 0; $i--) {
            $sum += ((int) $body[$i]) * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }
        $check = (10 - ($sum % 10)) % 10;

        return $check === (int) substr($digits, -1) ? $digits : 'SEM GTIN';
    }

    /** Card brand code (tBand) from the payment method id of Mercado Pago. */
    public static function cardBrand(?string $paymentMethodId): string
    {
        $id = strtolower(trim((string) $paymentMethodId));
        $id = (string) preg_replace('/^deb/', '', $id);

        return match (true) {
            str_contains($id, 'visa') => '01',
            str_contains($id, 'master') => '02',
            str_contains($id, 'amex') => '03',
            str_contains($id, 'sorocred') => '04',
            str_contains($id, 'diners') => '05',
            str_contains($id, 'elo') => '06',
            str_contains($id, 'hiper') => '07',
            str_contains($id, 'aura') => '08',
            str_contains($id, 'cabal') => '09',
            default => '99',
        };
    }

    /**
     * NF-e payment type (tPag) from the Mercado Pago payment_type_id.
     */
    public static function paymentType(?string $paymentTypeId, ?string $paymentMethodId = null): string
    {
        $method = strtolower(trim((string) $paymentMethodId));
        if ($method === 'pix') {
            return '17';
        }

        return match (strtolower(trim((string) $paymentTypeId))) {
            'credit_card' => '03',
            'debit_card', 'prepaid_card' => '04',
            'ticket' => '15',
            'bank_transfer' => $method === 'pix' || $method === '' ? '17' : '16',
            'account_money', 'digital_currency', 'digital_wallet' => '99',
            default => '99',
        };
    }

    /**
     * @return array{xml: string, key: string, errors: list<string>}
     */
    public function build(array $emit, array $sale): array
    {
        $make = new Make(self::SCHEMA);
        $make->setOnlyAscii(false);
        $make->setCheckGtin(false);

        $tpAmb = (int) ($sale['tpAmb'] ?? 2);
        $emitAddress = $emit['address'];
        $dest = $sale['dest'];
        $destAddress = $dest['address'];
        $emitUf = strtoupper((string) $emitAddress['UF']);
        $destUf = strtoupper((string) $destAddress['UF']);
        $interstate = $emitUf !== $destUf;
        $contributor = !empty($dest['IE']) && strtoupper((string) $dest['IE']) !== 'ISENTO';

        $infNFe = new \stdClass();
        $infNFe->versao = self::VERSION;
        $infNFe->Id = '';
        $infNFe->pk_nItem = '';
        $make->taginfNFe($infNFe);

        $ide = new \stdClass();
        $ide->cUF = self::ufCode($emitUf);
        $ide->cNF = $sale['cNF'] ?? null;
        $ide->natOp = mb_substr((string) ($sale['natOp'] ?? 'VENDA DE MERCADORIA'), 0, 60);
        $ide->mod = 55;
        $ide->serie = (int) $sale['serie'];
        $ide->nNF = (int) $sale['nNF'];
        $ide->dhEmi = (string) ($sale['dhEmi'] ?? (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i:sP'));
        $ide->dhSaiEnt = null;
        $ide->tpNF = 1;
        $ide->idDest = $interstate ? 2 : 1;
        $ide->cMunFG = (string) $emitAddress['cMun'];
        $ide->tpImp = 1;
        $ide->tpEmis = 1;
        $ide->cDV = 0;
        $ide->tpAmb = $tpAmb;
        $ide->finNFe = 1;
        $ide->indFinal = $contributor ? 0 : 1;
        $ide->indPres = (int) ($sale['indPres'] ?? 2);
        $ide->indIntermed = !empty($sale['intermediary']) ? 1 : 0;
        $ide->procEmi = 0;
        $ide->verProc = mb_substr((string) ($sale['verProc'] ?? 'ControleOnline ERP'), 0, 20);
        $ide->dhCont = null;
        $ide->xJust = null;
        $make->tagide($ide);

        $std = new \stdClass();
        $std->xNome = mb_substr((string) $emit['xNome'], 0, 60);
        $std->xFant = !empty($emit['xFant']) ? mb_substr((string) $emit['xFant'], 0, 60) : null;
        $std->IE = preg_replace('/\D+/', '', (string) $emit['IE']);
        $std->CRT = (int) ($emit['CRT'] ?? 1);
        $std->CNPJ = (string) $emit['CNPJ'];
        $make->tagemit($std);

        $std = new \stdClass();
        $std->xLgr = mb_substr((string) $emitAddress['xLgr'], 0, 60);
        $std->nro = mb_substr((string) ($emitAddress['nro'] ?: 'S/N'), 0, 60);
        $std->xCpl = !empty($emitAddress['xCpl']) ? mb_substr((string) $emitAddress['xCpl'], 0, 60) : null;
        $std->xBairro = mb_substr((string) $emitAddress['xBairro'], 0, 60);
        $std->cMun = (string) $emitAddress['cMun'];
        $std->xMun = (string) $emitAddress['xMun'];
        $std->UF = $emitUf;
        $std->CEP = str_pad((string) preg_replace('/\D+/', '', (string) $emitAddress['CEP']), 8, '0', STR_PAD_LEFT);
        $std->cPais = '1058';
        $std->xPais = 'Brasil';
        $std->fone = !empty($emitAddress['fone']) ? preg_replace('/\D+/', '', (string) $emitAddress['fone']) : null;
        $make->tagenderEmit($std);

        $std = new \stdClass();
        $std->xNome = mb_substr((string) $dest['xNome'], 0, 60);
        $document = preg_replace('/\D+/', '', (string) ($dest['document'] ?? '')) ?? '';
        if (strlen($document) === 14) {
            $std->CNPJ = $document;
        } else {
            $std->CPF = str_pad($document, 11, '0', STR_PAD_LEFT);
        }
        $std->indIEDest = $contributor ? 1 : 9;
        $std->IE = $contributor ? preg_replace('/\D+/', '', (string) $dest['IE']) : null;
        $std->email = !empty($dest['email']) ? mb_substr((string) $dest['email'], 0, 60) : null;
        $make->tagdest($std);

        $std = new \stdClass();
        $std->xLgr = mb_substr((string) ($destAddress['xLgr'] ?: 'NAO INFORMADO'), 0, 60);
        $std->nro = mb_substr((string) ($destAddress['nro'] ?: 'S/N'), 0, 60);
        $std->xCpl = !empty($destAddress['xCpl']) ? mb_substr((string) $destAddress['xCpl'], 0, 60) : null;
        $std->xBairro = mb_substr((string) ($destAddress['xBairro'] ?: 'NAO INFORMADO'), 0, 60);
        $std->cMun = (string) $destAddress['cMun'];
        $std->xMun = (string) $destAddress['xMun'];
        $std->UF = $destUf;
        $std->CEP = str_pad((string) preg_replace('/\D+/', '', (string) $destAddress['CEP']), 8, '0', STR_PAD_LEFT);
        $std->cPais = '1058';
        $std->xPais = 'Brasil';
        $std->fone = null;
        $make->tagenderDest($std);

        $items = array_values($sale['items']);
        $weights = array_map(static fn (array $item): float => round((float) $item['vProd'], 2), $items);
        $freightShares = self::apportion((float) ($sale['freight'] ?? 0), $weights);
        $otherShares = self::apportion((float) ($sale['other'] ?? 0), $weights);
        $discountShares = self::apportion((float) ($sale['discount'] ?? 0), $weights);

        foreach ($items as $index => $item) {
            $number = $index + 1;
            $unit = mb_substr((string) ($item['unit'] ?: 'UN'), 0, 6);
            $ean = self::gtin($item['ean'] ?? null);

            $std = new \stdClass();
            $std->item = $number;
            $std->cProd = mb_substr((string) $item['cProd'], 0, 60);
            $std->cEAN = $ean;
            $std->cEANTrib = $ean;
            $std->xProd = mb_substr((string) $item['xProd'], 0, 120);
            $std->NCM = (string) preg_replace('/\D+/', '', (string) $item['NCM']);
            $std->CEST = !empty($item['CEST']) ? preg_replace('/\D+/', '', (string) $item['CEST']) : null;
            $std->CFOP = (string) ($item['CFOP'] ?? self::cfop($emitUf, $destUf, !empty($item['ownProduction'])));
            $std->uCom = $unit;
            $std->uTrib = $unit;
            $std->qCom = self::qty((float) $item['qCom']);
            $std->qTrib = self::qty((float) $item['qCom']);
            $std->vUnCom = self::money10((float) $item['vUnCom']);
            $std->vUnTrib = self::money10((float) $item['vUnCom']);
            $std->vProd = self::money((float) $item['vProd']);
            $std->vFrete = ($freightShares[$index] ?? 0) > 0 ? self::money($freightShares[$index]) : null;
            $std->vOutro = ($otherShares[$index] ?? 0) > 0 ? self::money($otherShares[$index]) : null;
            $std->vDesc = ($discountShares[$index] ?? 0) > 0 ? self::money($discountShares[$index]) : null;
            $std->vSeg = null;
            $std->indTot = 1;
            $std->xPed = !empty($item['xPed']) ? mb_substr((string) $item['xPed'], 0, 15) : null;
            $std->nItemPed = !empty($item['xPed']) ? (string) $number : null;
            $make->tagprod($std);

            $std = new \stdClass();
            $std->item = $number;
            $std->vTotTrib = isset($item['vTotTrib']) ? self::money((float) $item['vTotTrib']) : null;
            $make->tagimposto($std);

            $std = new \stdClass();
            $std->item = $number;
            $std->orig = (int) ($item['orig'] ?? 0);
            $std->CSOSN = (string) ($item['CSOSN'] ?? '102');
            if ($std->CSOSN === '500') {
                $std->vBCSTRet = '0.00';
                $std->pST = '0.0000';
                $std->vICMSSTRet = '0.00';
            }
            $make->tagICMSSN($std);

            foreach (['PIS' => $item['PIS_CST'] ?? '49', 'COFINS' => $item['COFINS_CST'] ?? '49'] as $tax => $cst) {
                $std = new \stdClass();
                $std->item = $number;
                $std->CST = (string) $cst;
                if (!in_array($std->CST, ['04', '05', '06', '07', '08', '09'], true)) {
                    $std->vBC = '0.00';
                    $std->{'p' . $tax} = '0.0000';
                    $std->{'v' . $tax} = '0.00';
                }
                $tax === 'PIS' ? $make->tagPIS($std) : $make->tagCOFINS($std);
            }
        }

        $std = new \stdClass();
        $std->modFrete = (int) ($sale['modFrete'] ?? 0);
        $make->tagtransp($std);

        $std = new \stdClass();
        $std->vTroco = !empty($sale['vTroco']) && (float) $sale['vTroco'] > 0 ? self::money((float) $sale['vTroco']) : null;
        $make->tagpag($std);

        foreach ($sale['payments'] as $payment) {
            $std = new \stdClass();
            $std->indPag = 0;
            $std->tPag = (string) $payment['tPag'];
            $std->xPag = $std->tPag === '99' ? mb_substr((string) ($payment['xPag'] ?? 'Mercado Pago'), 0, 60) : null;
            $std->vPag = self::money((float) $payment['vPag']);
            if (in_array($std->tPag, ['03', '04'], true)) {
                $std->tpIntegra = 1;
                $std->CNPJ = (string) ($payment['CNPJ'] ?? self::MERCADO_LIVRE_CNPJ);
                $std->tBand = (string) ($payment['tBand'] ?? '99');
                $std->cAut = !empty($payment['cAut']) ? mb_substr((string) $payment['cAut'], 0, 20) : null;
            }
            $make->tagdetPag($std);
        }

        if (!empty($sale['intermediary'])) {
            $std = new \stdClass();
            $std->CNPJ = (string) ($sale['intermediary']['CNPJ'] ?? self::MERCADO_LIVRE_CNPJ);
            $std->idCadIntTran = mb_substr((string) ($sale['intermediary']['idCadIntTran'] ?? ''), 0, 60);
            $make->taginfIntermed($std);
        }

        if (!empty($sale['infCpl'])) {
            $std = new \stdClass();
            $std->infAdFisco = null;
            $std->infCpl = mb_substr((string) $sale['infCpl'], 0, 5000);
            $make->taginfAdic($std);
        }

        if (!empty($sale['respTec']['CNPJ'])) {
            $std = new \stdClass();
            $std->CNPJ = (string) $sale['respTec']['CNPJ'];
            $std->xContato = (string) ($sale['respTec']['xContato'] ?? 'Controle Online');
            $std->email = (string) ($sale['respTec']['email'] ?? 'suporte@controleonline.com');
            $std->fone = (string) preg_replace('/\D+/', '', (string) ($sale['respTec']['fone'] ?? '11999999999'));
            $make->taginfRespTec($std);
        }

        $xml = $make->getXML();

        return ['xml' => $xml, 'key' => $make->getChave(), 'errors' => array_values(array_map('strval', $make->getErrors()))];
    }

    private static function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }

    private static function money10(float $value): string
    {
        return number_format($value, 10, '.', '');
    }

    private static function qty(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
