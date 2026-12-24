<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\BankStatementParsingService;
use App\Service\ZahlungKategorisierungService;
use PHPUnit\Framework\TestCase;

final class LegacyNameSimilarityTest extends TestCase
{
    /** @dataProvider names */
    public function testExistingScoresRemainIdenticalForBothLegacyImplementations(string $left, string $right, float $score): void
    {
        foreach ([BankStatementParsingService::class, ZahlungKategorisierungService::class] as $class) {
            $service = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod($class, 'calculateNameSimilarity');
            $this->assertSame($score, $method->invoke($service, $left, $right));
        }
    }

    /** @return iterable<string, array{string, string, float}> */
    public static function names(): iterable
    {
        yield 'empty' => ['', '', 0.0];
        yield 'short words skipped' => ['ab', 'ab', 0.0];
        yield 'exact' => ['synthetic alpha', 'synthetic alpha', 1.0];
        yield 'partial' => ['synthetic alpha', 'synthetic beta', 0.5];
        yield 'shorter name' => ['synthetic', 'synthetic alpha', 1.0];
    }
}
