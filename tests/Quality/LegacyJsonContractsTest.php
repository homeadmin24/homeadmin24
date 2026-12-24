<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use App\Entity\AiQueryResponse;
use App\Entity\Dokument;
use App\Entity\HgaQualityFeedback;
use PHPUnit\Framework\TestCase;

final class LegacyJsonContractsTest extends TestCase
{
    public function testExistingJsonRoundTripsAreUnchanged(): void
    {
        $payload = ['year' => 2025, 'rows' => [['amount' => '12.34']], 'optional' => null];
        $this->assertSame($payload, (new AiQueryResponse())->setContext($payload)->getContext());
        $this->assertSame($payload, (new Dokument())->setHgaData($payload)->getHgaData());
        $this->assertSame($payload, (new HgaQualityFeedback())->setAiResult($payload)->getAiResult());
        $this->assertNull((new Dokument())->setHgaData(null)->getHgaData());
        $this->assertNull((new HgaQualityFeedback())->setAiResult(null)->getAiResult());
    }
}
