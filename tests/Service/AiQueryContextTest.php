<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\AiQueryResponse;
use App\Entity\Kostenkonto;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Repository\AiQueryResponseRepository;
use App\Repository\KostenkontoRepository;
use App\Service\AI\AIProviderInterface;
use App\Service\AI\ClaudeProvider;
use App\Service\AI\OllamaProvider;
use App\Service\AiQueryService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AiQueryContextTest extends TestCase
{
    public function testActiveAccountsRetainNullableLegacyValuesAndRequestedOrdering(): void
    {
        $account = (new Kostenkonto())->setNummer('synthetic-01')->setBezeichnung('Synthetic Category');
        $repository = $this->createMock(KostenkontoRepository::class);
        $repository->expects($this->once())->method('findBy')
            ->with(['isActive' => true], ['nummer' => 'ASC'])
            ->willReturn([$account, new Kostenkonto()]);

        $service = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AiQueryService::class, 'kostenkontoRepository'))->setValue($service, $repository);
        $method = new \ReflectionMethod(AiQueryService::class, 'getActiveKostenkonten');

        $this->assertSame([
            ['nummer' => 'synthetic-01', 'bezeichnung' => 'Synthetic Category'],
            ['nummer' => null, 'bezeichnung' => null],
        ], $method->invoke($service));
    }

    public function testUnitContextUsesExistingEntityContractWithoutProviders(): void
    {
        // This mapping has no dependencies; never construct or invoke an AI provider.
        $service = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AiQueryService::class, 'buildUnitContext');
        $unit = (new WegEinheit())->setNummer('synthetic-01')->setMiteigentuemer('Synthetic Owner')->setMiteigentumsanteile('290/1000');
        $this->assertSame(['nummer' => 'synthetic-01', 'eigentuemer' => 'Synthetic Owner', 'mea' => '290/1000'], $method->invoke($service, $unit));
        $this->assertSame(['nummer' => null, 'eigentuemer' => null, 'mea' => null], $method->invoke($service, new WegEinheit()));
    }

    public function testQueryFailureDoesNotLogPromptTotalsOrProviderException(): void
    {
        $query = 'SYNTHETIC_PRIVATE_QUERY';
        $repository = $this->createMock(KostenkontoRepository::class);
        $repository->method('findBy')->willReturn([]);
        $provider = $this->createMock(AIProviderInterface::class);
        $provider->method('getProviderName')->willReturn('synthetic');
        $provider->method('isAvailable')->willReturn(true);
        $provider->method('answerQuery')->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_PROVIDER_RESPONSE'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with('Processing AI query', [
            'query_length' => mb_strlen($query),
            'provider' => 'synthetic',
        ]);
        $logger->expects($this->once())->method('debug')->with('AI query context', [
            'context_keys' => ['available_kostenkonten', 'query_date'],
        ]);
        $logger->expects($this->once())->method('error')->with('AI query failed', [
            'provider' => 'synthetic',
            'exception_class' => \RuntimeException::class,
        ]);
        $service = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AiQueryService::class, 'kostenkontoRepository'))->setValue($service, $repository);
        (new \ReflectionProperty(AiQueryService::class, 'logger'))->setValue($service, $logger);
        $method = new \ReflectionMethod(AiQueryService::class, 'answerWithProvider');

        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        self::assertSame([
            'success' => false,
            'query' => $query,
            'error' => 'AI query failed',
        ], $method->invoke($service, $query, $provider, $weg));
    }

    public function testComparisonDoesNotExposeProviderExceptionText(): void
    {
        $repository = $this->createMock(KostenkontoRepository::class);
        $repository->method('findBy')->willReturn([]);
        $ollama = $this->createMock(OllamaProvider::class);
        $ollama->method('getProviderName')->willReturn('ollama');
        $ollama->method('isAvailable')->willReturn(true);
        $ollama->method('answerQuery')->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_RESPONSE'));
        $claude = $this->createMock(ClaudeProvider::class);
        $claude->method('getProviderName')->willReturn('claude');
        $claude->method('isAvailable')->willReturn(true);
        $claude->method('answerQuery')->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_RESPONSE'));
        $service = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AiQueryService::class, 'kostenkontoRepository'))->setValue($service, $repository);
        (new \ReflectionProperty(AiQueryService::class, 'ollamaProvider'))->setValue($service, $ollama);
        (new \ReflectionProperty(AiQueryService::class, 'claudeProvider'))->setValue($service, $claude);

        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        self::assertSame([
            'query' => 'SYNTHETIC_PRIVATE_QUERY',
            'context_size' => 2,
            'providers' => [
                'ollama' => ['available' => true, 'error' => 'Provider request failed'],
                'claude' => ['available' => true, 'error' => 'Provider request failed'],
            ],
        ], $service->compareProviders('SYNTHETIC_PRIVATE_QUERY', $weg));
    }

    public function testRatingLookupIsConstrainedToTheSelectedWeg(): void
    {
        $weg = $this->createMock(Weg::class);
        $responses = $this->createMock(AiQueryResponseRepository::class);
        $responses->expects($this->once())->method('findForWeg')
            ->with(44, $weg)
            ->willReturn(null);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('flush');
        $service = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AiQueryService::class, 'responseRepository'))->setValue($service, $responses);
        (new \ReflectionProperty(AiQueryService::class, 'entityManager'))->setValue($service, $entityManager);

        self::assertFalse($service->rateResponse(44, 'good', $weg));
    }

    public function testSuccessfulQueryStoresResponseUnderSelectedWegAndKeepsInternalIdOutOfContext(): void
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        $provider = $this->createMock(OllamaProvider::class);
        $provider->method('isAvailable')->willReturn(true);
        $provider->method('getProviderName')->willReturn('ollama');
        $provider->method('getEstimatedCost')->willReturn(0.0);
        $provider->expects($this->once())->method('answerQuery')
            ->with('synthetic query', $this->callback(static fn (array $context): bool => 11 === ($context['_weg_id'] ?? null)))
            ->willReturn('synthetic answer');
        $accounts = $this->createMock(KostenkontoRepository::class);
        $accounts->method('findBy')->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $storedResponse = null;
        $entityManager->expects($this->once())->method('persist')->willReturnCallback(
            static function (AiQueryResponse $response) use (&$storedResponse): void {
                $storedResponse = $response;
            },
        );
        $entityManager->expects($this->once())->method('flush');
        $service = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AiQueryService::class, 'ollamaProvider'))->setValue($service, $provider);
        (new \ReflectionProperty(AiQueryService::class, 'entityManager'))->setValue($service, $entityManager);
        (new \ReflectionProperty(AiQueryService::class, 'kostenkontoRepository'))->setValue($service, $accounts);
        (new \ReflectionProperty(AiQueryService::class, 'logger'))->setValue($service, new \Psr\Log\NullLogger());

        $result = $service->answerWithOllama('synthetic query', $weg);

        self::assertTrue($result['success']);
        self::assertInstanceOf(AiQueryResponse::class, $storedResponse);
        self::assertSame(11, $storedResponse->getWeg()?->getId());
        self::assertArrayNotHasKey('_weg_id', $storedResponse->getContext());
    }
}
