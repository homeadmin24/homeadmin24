<?php

declare(strict_types=1);

namespace App\Tests\Service\AI;

use App\Repository\AiQueryResponseRepository;
use App\Service\OllamaService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OllamaAvailabilityTest extends TestCase
{
    /** @dataProvider disabledOperations */
    public function testDisabledServiceNeverSendsRequest(string $operation): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->never())->method('request');
        $service = new OllamaService($client, new NullLogger(), $this->createMock(AiQueryResponseRepository::class));
        $this->assertFalse($service->isEnabled());
        $this->assertFalse($service->isOllamaAvailable());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OllamaService is disabled in this environment');

        match ($operation) {
            'query' => $service->answerQuery('Synthetic query', []),
            'invoice' => $service->extractInvoiceData('Synthetic invoice'),
            'quality' => $service->analyzeHgaQuality('Synthetic quality prompt'),
            'categorization' => $service->suggestKostenkonto('Synthetic payment', 'Synthetic Partner', 1.0),
            default => throw new \LogicException('Unknown synthetic test operation'),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function disabledOperations(): iterable
    {
        foreach (['query', 'invoice', 'quality', 'categorization'] as $operation) {
            yield $operation => [$operation];
        }
    }

    public function testAvailabilityFailureDoesNotLogSensitiveExceptionOrUrl(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())->method('request')
            ->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_PROMPT_CONTENT'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Ollama not available', [
            'exception_class' => \RuntimeException::class,
        ]);
        $service = new OllamaService(
            $client,
            $logger,
            $this->createMock(AiQueryResponseRepository::class),
            enabled: true,
        );

        self::assertFalse($service->isOllamaAvailable());
    }

    public function testQueryPromptUsesFewShotExamplesOnlyFromSelectedWeg(): void
    {
        $responses = $this->createMock(AiQueryResponseRepository::class);
        $responses->expects($this->once())->method('getGoodClaudeExamplesForWeg')->with(11, 5)->willReturn([]);
        $service = new OllamaService(
            $this->createMock(HttpClientInterface::class),
            new NullLogger(),
            $responses,
            enabled: true,
        );
        $method = new \ReflectionMethod($service, 'buildQueryPrompt');
        $prompt = $method->invoke($service, 'Synthetic query', ['_weg_id' => 11, 'available_kostenkonten' => []]);

        self::assertStringNotContainsString('_weg_id', $prompt);
        self::assertStringNotContainsString('Weg 11', $prompt);
    }

    public function testGenerationFailureDoesNotLogOrChainSensitiveException(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())->method('request')
            ->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_PROMPT_CONTENT'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Ollama request failed', [
            'exception_class' => \RuntimeException::class,
            'model' => 'llama3.1:8b',
        ]);
        $service = new OllamaService(
            $client,
            $logger,
            $this->createMock(AiQueryResponseRepository::class),
            enabled: true,
        );
        $method = new \ReflectionMethod($service, 'generate');

        try {
            $method->invoke($service, 'SYNTHETIC_PRIVATE_PROMPT_CONTENT');
            self::fail('Transport failure must fail closed');
        } catch (\RuntimeException $exception) {
            self::assertSame('Ollama request failed', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }
}
