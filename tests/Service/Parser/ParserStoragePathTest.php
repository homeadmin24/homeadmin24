<?php

declare(strict_types=1);

namespace App\Tests\Service\Parser;

use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Service\AI\ClaudeProvider;
use App\Service\AI\DocIntelProvider;
use App\Service\OllamaService;
use App\Service\Parser\GenericRegexParser;
use App\Service\Parser\LlmParser;
use App\Service\Parser\MaassParser;
use App\Service\PdfRenderService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ParserStoragePathTest extends TestCase
{
    /** @dataProvider parserTypes */
    public function testUnsafeStoredPathIsRejectedBeforeExtraction(string $type): void
    {
        $root = sys_get_temp_dir() . '/ha24-parser-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root . '/data/dokumente', 0700, true));
        try {
            $parser = match ($type) {
                'maass' => new MaassParser($root),
                'regex' => new GenericRegexParser(new Dienstleister(), $root),
                'llm' => $this->llmParser($root),
                default => throw new \LogicException('Unknown synthetic parser type.'),
            };
            $this->expectException(\InvalidArgumentException::class);
            $parser->parse((new Dokument())->setDateipfad('../outside/synthetic.pdf'));
        } finally {
            rmdir($root . '/data/dokumente');
            rmdir($root . '/data');
            rmdir($root);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function parserTypes(): iterable
    {
        yield 'Maass' => ['maass'];
        yield 'regex' => ['regex'];
        yield 'LLM' => ['llm'];
    }

    public function testLlmExtractionFailureDoesNotLogOrChainDocumentText(): void
    {
        $ollama = $this->createMock(OllamaService::class);
        $ollama->method('isEnabled')->willReturn(true);
        $ollama->method('extractInvoiceData')->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_INVOICE_CONTENT'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('LlmParser: AI extraction failed', [
            'provider' => 'ollama',
            'exception_class' => \RuntimeException::class,
        ]);
        $parser = new LlmParser(
            $ollama,
            $this->createMock(ClaudeProvider::class),
            $this->createMock(DocIntelProvider::class),
            $this->createMock(PdfRenderService::class),
            $logger,
        );
        $method = new \ReflectionMethod($parser, 'extractWithAI');

        try {
            $method->invoke($parser, 'SYNTHETIC_PRIVATE_INVOICE_CONTENT');
            self::fail('Provider failure must fail closed');
        } catch (\RuntimeException $exception) {
            self::assertSame('AI extraction failed with ollama', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    private function llmParser(string $root): LlmParser
    {
        $ollama = $this->createMock(OllamaService::class);
        $ollama->expects($this->never())->method('analyzeHgaQuality');
        $docIntel = $this->createMock(DocIntelProvider::class);
        $docIntel->expects($this->never())->method('extractInvoiceDataFromImages');
        $renderer = $this->createMock(PdfRenderService::class);
        $renderer->expects($this->never())->method('renderToImages');

        return new LlmParser(
            $ollama,
            $this->createMock(ClaudeProvider::class),
            $docIntel,
            $renderer,
            $this->createMock(LoggerInterface::class),
            $root,
        );
    }
}
