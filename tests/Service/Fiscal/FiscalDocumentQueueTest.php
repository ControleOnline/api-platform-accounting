<?php

namespace ControleOnline\Tests\Service\Fiscal;

use ControleOnline\Service\Fiscal\FiscalDocumentQueue;
use PHPUnit\Framework\TestCase;

final class FiscalDocumentQueueTest extends TestCase
{
    public function testSummaryWithoutFullNfeIsPending(): void
    {
        $pending = str_repeat('1', 44);
        $done = str_repeat('2', 44);
        $headers = [
            '{"webhook":{"event_id":"7:summary:' . $pending . '","source":"sefaz-dfe"}}',
            '{"webhook":{"event_id":"7:summary:' . $done . '","source":"sefaz-dfe"}}',
            '{"webhook":{"event_id":"7:nfe:' . $done . '","source":"sefaz-dfe"}}',
            '{"webhook":{"event_id":"7:summary:nsu123","source":"sefaz-dfe"}}',
            null,
        ];

        $this->assertSame([$pending], FiscalDocumentQueue::keysWithoutNfe($headers));
    }
}
