<?php

declare(strict_types=1);

namespace App\Tests\Service\Hga;

use App\Entity\Dokument;
use App\Entity\Weg;
use App\Repository\HgaQualityFeedbackRepository;
use App\Service\AI\ClaudeProvider;
use App\Service\Hga\HgaQualityCheckService;
use App\Service\OllamaService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class HgaQualityLoggingTest extends TestCase
{
    public function testDebugPromptUsesOnlyFeedbackForDocumentWeg(): void
    {
        $weg = new Weg();
        $feedback = $this->createMock(HgaQualityFeedbackRepository::class);
        $feedback->expects($this->never())->method('getRecentIssues');
        $feedback->expects($this->once())->method('getRecentIssuesForWeg')
            ->with($weg, 10)->willReturn([]);
        $service = new HgaQualityCheckService(
            $feedback,
            $this->createMock(OllamaService::class),
            $this->createMock(ClaudeProvider::class),
            $this->createMock(LoggerInterface::class),
        );

        $prompt = $service->getDebugPrompt((new Dokument())->setWeg($weg)->setHgaData(['year' => 2025]));
        self::assertStringContainsString('ABRECHNUNGSJAHR: 2025', $prompt);
    }

    public function testUnassignedDocumentNeverLoadsGlobalFeedback(): void
    {
        $feedback = $this->createMock(HgaQualityFeedbackRepository::class);
        $feedback->expects($this->never())->method('getRecentIssues');
        $feedback->expects($this->never())->method('getRecentIssuesForWeg');
        $service = new HgaQualityCheckService(
            $feedback,
            $this->createMock(OllamaService::class),
            $this->createMock(ClaudeProvider::class),
            $this->createMock(LoggerInterface::class),
        );

        $prompt = $service->getDebugPrompt((new Dokument())->setHgaData(['year' => 2025]));
        self::assertStringNotContainsString('WICHTIG - NUTZER HABEN', $prompt);
    }

    /** @dataProvider providerNames */
    public function testLogsOnlyMetadataAndPreservesReturnedAnalysis(string $providerName): void
    {
        $response = [
            'overall_assessment' => 'pass',
            'confidence' => 0.9,
            'issues_found' => [],
            'summary' => 'synthetic-response-sentinel',
        ];
        $provider = $this->createMock(ClaudeProvider::class);
        $provider->method('isAvailable')->willReturn(true);

        $contexts = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('info')
            ->willReturnCallback(static function (string $message, array $context) use (&$contexts): void {
                $contexts[] = $context;
            });
        $feedback = $this->createMock(HgaQualityFeedbackRepository::class);
        $feedback->expects($this->never())->method('getRecentIssues');
        $ollama = $this->createMock(OllamaService::class);
        $activeProvider = 'claude' === $providerName ? $provider : $ollama;
        $inactiveProvider = 'claude' === $providerName ? $ollama : $provider;
        $activeProvider->expects($this->once())->method('analyzeHgaQuality')
            ->with($this->callback(static fn (string $prompt): bool => str_contains($prompt, 'synthetic-owner-sentinel')))
            ->willReturn($response);
        $inactiveProvider->expects($this->never())->method('analyzeHgaQuality');

        $service = new HgaQualityCheckService($feedback, $ollama, $provider, $logger);
        $document = (new Dokument())->setHgaData(['year' => 2025, 'einheit' => ['eigentuemer' => 'synthetic-owner-sentinel']]);
        $result = $service->runQualityChecks($document, $providerName, false);

        $this->assertSame($response, $result['ai_analysis']);
        $this->assertSame('critical', $result['status'], 'AI pass cannot downgrade missing-payment critical check.');
        $this->assertCount(2, $contexts);
        $this->assertSame(['provider', 'prompt_length'], array_keys($contexts[0]));
        $this->assertSame(['provider' => $providerName, 'response_received' => true], $contexts[1]);
        $serialized = json_encode($contexts, \JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('synthetic-owner-sentinel', $serialized);
        $this->assertStringNotContainsString('synthetic-response-sentinel', $serialized);
    }

    /** @return iterable<string, array{string}> */
    public static function providerNames(): iterable
    {
        yield 'cloud adapter mocked' => ['claude'];
        yield 'local adapter mocked' => ['ollama'];
    }

    public function testProviderFailureDoesNotLogExceptionTextOrTrace(): void
    {
        $provider = $this->createMock(ClaudeProvider::class);
        $provider->method('isAvailable')->willReturn(true);
        $provider->method('analyzeHgaQuality')->willThrowException(new \RuntimeException('synthetic-sensitive-error-sentinel'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('AI analysis failed', [
            'provider' => 'claude',
            'exception_class' => \RuntimeException::class,
        ]);
        $service = new HgaQualityCheckService(
            $this->createMock(HgaQualityFeedbackRepository::class),
            $this->createMock(OllamaService::class),
            $provider,
            $logger,
        );
        $document = (new Dokument())->setHgaData(['year' => 2025]);
        $hadDebug = \array_key_exists('APP_DEBUG', $_ENV);
        $previousDebug = $_ENV['APP_DEBUG'] ?? null;
        $_ENV['APP_DEBUG'] = false;
        try {
            $result = $service->runQualityChecks($document, 'claude', false);
            $this->assertNull($result['ai_analysis']);
            $this->assertSame('critical', $result['status']);
        } finally {
            if ($hadDebug) {
                $_ENV['APP_DEBUG'] = $previousDebug;
            } else {
                unset($_ENV['APP_DEBUG']);
            }
        }
    }
}
