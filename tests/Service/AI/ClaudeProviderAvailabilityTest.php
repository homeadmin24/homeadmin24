<?php

declare(strict_types=1);

namespace App\Tests\Service\AI;

use App\Service\AI\ClaudeProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ClaudeProviderAvailabilityTest extends TestCase
{
    /**
     * @dataProvider unavailableConfigurations
     */
    public function testUnavailableProviderNeverSendsRequest(string $key, bool $enabled, bool $globallyEnabled): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->never())->method('request');
        $provider = new ClaudeProvider($client, new NullLogger(), $key, $enabled, $globallyEnabled);

        $this->assertFalse($provider->isAvailable());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ClaudeProvider is not available');
        $provider->answerQuery('Synthetic query', ['year' => 2025]);
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function unavailableConfigurations(): iterable
    {
        yield 'default disabled' => ['', false, true];
        yield 'disabled with synthetic key' => ['synthetic-not-a-secret', false, true];
        yield 'enabled without key' => ['', true, true];
        yield 'global off overrides provider enabled' => ['synthetic-not-a-secret', true, false];
    }

    public function testTransportFailureDoesNotLogOrChainSensitiveException(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->once())->method('request')->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_DOCUMENT_CONTENT'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('Claude request failed', [
            'exception_class' => \RuntimeException::class,
            'model' => 'claude-3-haiku-20240307',
        ]);
        $provider = new ClaudeProvider($client, $logger, 'synthetic-not-a-secret', true);

        try {
            $provider->answerQuery('Synthetic query', []);
            self::fail('Transport failure must fail closed');
        } catch (\RuntimeException $exception) {
            self::assertSame('Claude API request failed', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }
}
