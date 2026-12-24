<?php

declare(strict_types=1);

namespace App\Tests\Service\AI;

use App\Repository\AiQueryResponseRepository;
use App\Service\AI\ClaudeProvider;
use App\Service\OllamaService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class LegacyProviderJsonTest extends TestCase
{
    /** @dataProvider providerNames */
    public function testLegacyJsonAndMarkdownFallbackRemainUnchanged(string $name): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $provider = $this->provider($name, $logger);
        $method = new \ReflectionMethod($provider, 'extractJson');
        $expected = ['synthetic' => 'unvalidated legacy field', 'unknown' => null];
        $json = json_encode($expected, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $method->invoke($provider, $json));
        $this->assertSame($expected, $method->invoke($provider, "```json\n" . $json . "\n```"));
        $this->assertSame($expected, $method->invoke($provider, 'Synthetic prefix ' . $json . ' synthetic suffix'));
    }

    /** @dataProvider providerNames */
    public function testMalformedResponseIsNotCopiedIntoLogs(string $name): void
    {
        $response = 'synthetic-sensitive-response-sentinel';
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Could not extract JSON from ' . ('claude' === $name ? 'Claude' : 'Ollama') . ' response',
            ['response_length' => mb_strlen($response), 'exception_class' => \JsonException::class],
        );
        $provider = $this->provider($name, $logger);
        $method = new \ReflectionMethod($provider, 'extractJson');

        try {
            $method->invoke($provider, $response);
            $this->fail('Malformed provider output must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'claude' === $name
                    ? 'Could not extract JSON from Claude response.'
                    : 'Could not extract JSON from LLM response.',
                $exception->getMessage(),
            );
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString($response, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function providerNames(): iterable
    {
        yield 'claude' => ['claude'];
        yield 'ollama' => ['ollama'];
    }

    private function provider(string $name, LoggerInterface $logger): ClaudeProvider|OllamaService
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->never())->method('request');

        return 'claude' === $name
            ? new ClaudeProvider($client, $logger)
            : new OllamaService($client, $logger, $this->createMock(AiQueryResponseRepository::class));
    }
}
