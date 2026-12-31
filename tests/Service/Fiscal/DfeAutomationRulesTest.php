<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\DfeAutomationRules;
use PHPUnit\Framework\TestCase;

final class DfeAutomationRulesTest extends TestCase
{
    public function testDefaultsFollowTheCertificate(): void
    {
        self::assertSame('sync', DfeAutomationRules::autoMode(null, null, null, true));
        self::assertSame('', DfeAutomationRules::autoMode(null, null, null, false));
        self::assertSame('sync', DfeAutomationRules::autoMode('', '', '', true));
    }

    public function testExplicitSettingsWin(): void
    {
        self::assertSame('', DfeAutomationRules::autoMode('0', '1', 'manifest', true));
        self::assertSame('sync', DfeAutomationRules::autoMode('1', '0', 'manifest', true));
        self::assertSame('manifest', DfeAutomationRules::autoMode('1', '1', 'sync', true));
        self::assertSame('sync', DfeAutomationRules::autoMode(null, '0', null, true));
        self::assertSame('manifest', DfeAutomationRules::autoMode(null, '1', null, true));
        self::assertSame('sync', DfeAutomationRules::autoMode(null, '0', 'manifest', true));
        self::assertSame('sync', DfeAutomationRules::autoMode('1', null, null, true));
    }

    public function testOlderSettingKeepsWorking(): void
    {
        self::assertSame('manifest', DfeAutomationRules::autoMode(null, null, 'manifest', false));
        self::assertSame('sync', DfeAutomationRules::autoMode(null, null, 'sync', true));
        self::assertSame('', DfeAutomationRules::autoMode(null, null, 'off', true));
    }

    public function testOnlyTheTransitionCounts(): void
    {
        self::assertTrue(DfeAutomationRules::becamePaid('pending', 'closed'));
        self::assertTrue(DfeAutomationRules::becamePaid(null, 'paid'));
        self::assertFalse(DfeAutomationRules::becamePaid('closed', 'closed'));
        self::assertFalse(DfeAutomationRules::becamePaid('pending', 'canceled'));
        self::assertTrue(DfeAutomationRules::becameCanceled('open', 'canceled'));
        self::assertFalse(DfeAutomationRules::becameCanceled('cancelled', 'canceled'));
    }

    public function testEventChoice(): void
    {
        self::assertSame(210200, DfeAutomationRules::eventForPayment(false));
        self::assertNull(DfeAutomationRules::eventForPayment(true));
        self::assertSame(210220, DfeAutomationRules::eventForCancellation(false, false, false));
        self::assertNull(DfeAutomationRules::eventForCancellation(true, false, false));
        self::assertNull(DfeAutomationRules::eventForCancellation(false, true, false));
        self::assertNull(DfeAutomationRules::eventForCancellation(false, false, true));
    }

    public function testOnlyNfeReceivedByTheCompany(): void
    {
        $company = '11111111000111';
        $issuer = '22222222000122';
        $key = static fn (string $cnpj, string $model): string => '3526' . '12' . $cnpj . $model . str_repeat('1', 22);
        $xml = static fn (string $cnpj): string => "<NFe><dest><CNPJ>$cnpj</CNPJ></dest></NFe>";

        self::assertTrue(DfeAutomationRules::isPurchaseNote($key($issuer, '55'), $company, $xml($company)));
        self::assertFalse(DfeAutomationRules::isPurchaseNote($key($issuer, '65'), $company, $xml($company)));
        self::assertFalse(DfeAutomationRules::isPurchaseNote($key($company, '55'), $company, $xml($company)));
        self::assertFalse(DfeAutomationRules::isPurchaseNote($key($issuer, '55'), $company, $xml($issuer)));
        self::assertFalse(DfeAutomationRules::isPurchaseNote('', $company, $xml($company)));
    }

    public function testAcceptedEventStatus(): void
    {
        self::assertTrue(DfeAutomationRules::eventAccepted('135'));
        self::assertTrue(DfeAutomationRules::eventAccepted('573'));
        self::assertFalse(DfeAutomationRules::eventAccepted('596'));
        self::assertFalse(DfeAutomationRules::eventAccepted(''));
    }
}
