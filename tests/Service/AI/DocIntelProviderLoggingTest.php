<?php

declare(strict_types=1);

namespace App\Tests\Service\AI;

use App\Service\AI\DocIntelProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class DocIntelProviderLoggingTest extends TestCase
{
    public function testDisabledProviderDoesNotReadFilesOrMakeRequests(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->never())->method('request');
        $provider = new DocIntelProvider($client, $this->createMock(LoggerInterface::class), enabled: false);

        $this->expectExceptionMessage('DocIntelProvider is not available');
        $provider->extractInvoiceDataFromImages(['/nonexistent/synthetic.png']);
    }

    public function testGlobalOffOverridesEnabledProviderWithoutReadingFilesOrSendingRequest(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects($this->never())->method('request');
        $provider = new DocIntelProvider($client, $this->createMock(LoggerInterface::class), enabled: true, globallyEnabled: false);

        $this->assertFalse($provider->isAvailable());
        $this->expectExceptionMessage('DocIntelProvider is not available');
        $provider->extractInvoiceDataFromImages(['/nonexistent/synthetic.png']);
    }

    /** @dataProvider failures */
    public function testProviderFailureDoesNotLogSensitiveResponseOrExceptionText(bool $transportFailure): void
    {
        $image = tempnam(sys_get_temp_dir(), 'ha24-docintel-');
        self::assertNotFalse($image);
        file_put_contents($image, 'synthetic image');
        try {
            $client = $this->createMock(HttpClientInterface::class);
            $logger = $this->createMock(LoggerInterface::class);
            if ($transportFailure) {
                $client->method('request')->willThrowException(new \RuntimeException('PRIVATE_SYNTHETIC_DOCUMENT_CONTENT'));
                $logger->expects($this->once())->method('error')->with(
                    'DocIntelProvider request failed',
                    ['exception_class' => \RuntimeException::class]
                );
            } else {
                $response = $this->createMock(ResponseInterface::class);
                $response->method('toArray')->willReturn(['fields' => 'PRIVATE_SYNTHETIC_DOCUMENT_CONTENT']);
                $client->method('request')->willReturn($response);
                $logger->expects($this->once())->method('warning')->with(
                    'DocIntelProvider: unexpected response',
                    ['response_type' => 'array']
                );
            }
            $provider = new DocIntelProvider($client, $logger, enabled: true);
            try {
                $provider->extractInvoiceDataFromImages([$image]);
                self::fail('Invalid provider result was accepted.');
            } catch (\RuntimeException $exception) {
                self::assertStringNotContainsString('PRIVATE_SYNTHETIC_DOCUMENT_CONTENT', $exception->getMessage());
                self::assertNull($exception->getPrevious());
            }
        } finally {
            unlink($image);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function failures(): iterable
    {
        yield 'transport exception' => [true];
        yield 'invalid structure' => [false];
    }
}
