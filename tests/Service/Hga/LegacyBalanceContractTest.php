<?php

declare(strict_types=1);

namespace App\Tests\Service\Hga;

use App\Service\Hga\HgaService;
use PHPUnit\Framework\TestCase;

final class LegacyBalanceContractTest extends TestCase
{
    public function testNumericJsonYearKeysRemainReadableWithoutInventingMissingBalances(): void
    {
        $service = (new \ReflectionClass(HgaService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(HgaService::class, 'getVermoegenYearBalances');
        $overrides = json_decode('{"2025":{"hausgeld":{"start":12.34,"end":0},"ruecklagen":{"start":-1.25}}}', true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame([2025], array_keys($overrides));
        $this->assertSame([
            'hausgeld_start' => 12.34,
            'hausgeld_end' => 0.0,
            'ruecklage_start' => -1.25,
            'ruecklage_end' => null,
        ], $method->invoke($service, $overrides, 2025));
        $this->assertSame([
            'hausgeld_start' => null,
            'hausgeld_end' => null,
            'ruecklage_start' => null,
            'ruecklage_end' => null,
        ], $method->invoke($service, $overrides, 2024));
    }
}
