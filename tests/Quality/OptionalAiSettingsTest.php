<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Pages that depend on the AI services only indirectly, such as the document upload, must work without AI settings. */
final class OptionalAiSettingsTest extends TestCase
{
    public function testEveryAiAddressHasADefault(): void
    {
        $root = \dirname(__DIR__, 2);
        $config = Yaml::parseFile($root . '/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($config);

        preg_match_all('/%env\((?:\w+:)*((?:OLLAMA|DOCINTEL)_\w+)\)%/', (string) file_get_contents($root . '/config/services.yaml'), $used);
        self::assertNotEmpty($used[1]);
        foreach (array_unique($used[1]) as $name) {
            self::assertArrayHasKey("env($name)", $config['parameters'] ?? [], $name . ' needs a default');
        }
    }
}
