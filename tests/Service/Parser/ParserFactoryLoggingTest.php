<?php

declare(strict_types=1);

namespace App\Tests\Service\Parser;

use App\Entity\Dienstleister;
use App\Service\AI\ClaudeProvider;
use App\Service\AI\DocIntelProvider;
use App\Service\OllamaService;
use App\Service\Parser\GenericRegexParser;
use App\Service\Parser\LlmParser;
use App\Service\Parser\ParserFactory;
use App\Service\PdfRenderService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ParserFactoryLoggingTest extends TestCase
{
    /** @dataProvider availability */
    public function testFallbackLogsDoNotIncludeVendorName(bool $available): void
    {
        $ollama = $this->createMock(OllamaService::class);
        $ollama->method('isEnabled')->willReturn($available);
        $ollama->method('isOllamaAvailable')->willReturn($available);
        $logger = $this->createMock(LoggerInterface::class);
        if ($available) {
            $logger->expects($this->once())->method('info')->with(
                'ParserFactory: Using LlmParser as fallback',
                ['provider' => 'ollama'],
            );
            $logger->expects($this->never())->method('warning');
        } else {
            $logger->expects($this->once())->method('warning')->with(
                'ParserFactory: No parser configured and LLM not available',
            );
            $logger->expects($this->never())->method('info');
        }
        $factory = new ParserFactory(
            '/synthetic',
            $ollama,
            $this->createMock(ClaudeProvider::class),
            $this->createMock(DocIntelProvider::class),
            $this->createMock(PdfRenderService::class),
            $logger,
        );
        $vendor = (new Dienstleister())->setBezeichnung('SYNTHETIC_PRIVATE_VENDOR');

        $parser = $factory->createParser($vendor);
        self::assertInstanceOf($available ? LlmParser::class : GenericRegexParser::class, $parser);
    }

    /** @return iterable<string, array{bool}> */
    public static function availability(): iterable
    {
        yield 'AI fallback' => [true];
        yield 'no AI fallback' => [false];
    }
}
