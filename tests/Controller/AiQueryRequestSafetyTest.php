<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Accounting\Value\WegMembershipRole;
use App\Controller\Api\AiQueryController;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use App\Security\WegMembershipAccess;
use App\Service\AiQueryService;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AiQueryRequestSafetyTest extends TestCase
{
    /** @dataProvider postActions */
    public function testMissingCsrfBlocksProviderAndRatingWrites(string $action): void
    {
        $service = $this->createMock(AiQueryService::class);
        $service->expects($this->never())->method('answerWithOllama');
        $service->expects($this->never())->method('answerWithClaude');
        $service->expects($this->never())->method('compareProviders');
        $service->expects($this->never())->method('rateResponse');
        $controller = $this->controller($service, false);
        $request = $this->request('{"query":"synthetic","rating":"good"}');
        $previousEnvironment = $_ENV['APP_ENV'] ?? null;
        $_ENV['APP_ENV'] = 'dev';
        try {
            $response = match ($action) {
                'ollama' => $controller->queryOllama($request),
                'claude' => $controller->queryClaude($request),
                'compare' => $controller->queryCompare($request),
                'legacy' => $controller->query($request),
                'rate' => $controller->rateResponse(1, $request),
                default => throw new \LogicException('Unknown synthetic action'),
            };
        } finally {
            if (null === $previousEnvironment) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $previousEnvironment;
            }
        }

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'Invalid CSRF token'], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function postActions(): iterable
    {
        foreach (['ollama', 'claude', 'compare', 'legacy', 'rate'] as $action) {
            yield $action => [$action];
        }
    }

    /** @dataProvider malformedQueries */
    public function testMalformedQueryPayloadDoesNotInvokeProvider(string $body): void
    {
        $service = $this->createMock(AiQueryService::class);
        $service->expects($this->never())->method('answerWithOllama');
        $controller = $this->controller($service, true);

        $response = $controller->queryOllama($this->request($body, 'synthetic-token'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'Query parameter is required'], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedQueries(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'JSON list' => ['[]'];
        yield 'non-string query' => ['{"query":["synthetic"]}'];
        yield 'blank query' => ['{"query":"  "}'];
    }

    public function testUnexpectedServiceExceptionIsNotReturnedToClient(): void
    {
        $service = $this->createMock(AiQueryService::class);
        $service->expects($this->once())->method('answerWithOllama')
            ->with('synthetic', $this->callback(static fn (Weg $weg): bool => 11 === $weg->getId()))
            ->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_PROVIDER_RESPONSE'));
        $controller = $this->controller($service, true);

        $response = $controller->queryOllama($this->request('{"query":"synthetic","weg_id":11}', 'synthetic-token'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'AI query failed'], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /** @dataProvider validQueryActions */
    public function testValidCsrfPreservesQueryEndpoint(string $action): void
    {
        $service = $this->createMock(AiQueryService::class);
        $expected = 'compare' === $action
            ? ['query' => 'synthetic', 'context_size' => 0, 'providers' => []]
            : ['success' => true, 'query' => 'synthetic', 'answer' => 'synthetic answer', 'provider' => $action, 'response_time' => 0.25, 'cost' => 0.5, 'response_id' => null];
        if ('claude' === $action) {
            $service->expects($this->once())->method('answerWithClaude')->with('synthetic', $this->callback(static fn (Weg $weg): bool => 11 === $weg->getId()))->willReturn($expected);
        } elseif ('compare' === $action) {
            $service->expects($this->once())->method('compareProviders')->with('synthetic', $this->callback(static fn (Weg $weg): bool => 11 === $weg->getId()))->willReturn($expected);
        } else {
            $service->expects($this->once())->method('answerWithOllama')->with('synthetic', $this->callback(static fn (Weg $weg): bool => 11 === $weg->getId()))->willReturn($expected);
        }
        $controller = $this->controller($service, true);
        $request = $this->request('{"query":"synthetic","weg_id":11}', 'synthetic-token');
        $previousEnvironment = $_ENV['APP_ENV'] ?? null;
        $_ENV['APP_ENV'] = 'dev';
        try {
            $response = match ($action) {
                'ollama' => $controller->queryOllama($request),
                'claude' => $controller->queryClaude($request),
                'compare' => $controller->queryCompare($request),
                'legacy' => $controller->query($request),
                default => throw new \LogicException('Unknown synthetic action'),
            };
        } finally {
            if (null === $previousEnvironment) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $previousEnvironment;
            }
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($expected, json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function validQueryActions(): iterable
    {
        foreach (['ollama', 'claude', 'compare', 'legacy'] as $action) {
            yield $action => [$action];
        }
    }

    public function testValidRatingReachesExistingService(): void
    {
        $service = $this->createMock(AiQueryService::class);
        $service->expects($this->once())->method('rateResponse')->with(7, 'good', $this->callback(static fn (Weg $weg): bool => 11 === $weg->getId()))->willReturn(true);
        $controller = $this->controller($service, true);

        $response = $controller->rateResponse(7, $this->request('{"rating":"good","weg_id":11}', 'synthetic-token'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'message' => 'Rating saved'], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testRequestForUnassignedWegCannotInvokeProvider(): void
    {
        $service = $this->createMock(AiQueryService::class);
        $service->expects($this->never())->method('answerWithOllama');
        $controller = $this->controller($service, true);
        $response = $controller->queryOllama($this->request('{"query":"synthetic","weg_id":12}', 'synthetic-token'));
        self::assertSame(404, $response->getStatusCode());
    }

    public function testMissingWegBlocksProvider(): void
    {
        $service = $this->createMock(AiQueryService::class);
        $service->expects($this->never())->method('answerWithOllama');
        $response = $this->controller($service, true)->queryOllama(
            $this->request('{"query":"synthetic"}', 'synthetic-token'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['success' => false, 'error' => 'A WEG selection is required'], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    private function controller(AiQueryService $service, bool $validCsrf): AiQueryController
    {
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $token): bool => $validCsrf
            && \in_array($token->getId(), ['ai_query', 'ai_rate'], true)
            && 'synthetic-token' === $token->getValue());
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $wegs = $this->createMock(WegRepository::class);
        $wegA = $this->weg();
        $wegB = $this->weg(12);
        $wegs->method('find')->willReturnCallback(static fn (int $id): ?Weg => 11 === $id ? $wegA : (12 === $id ? $wegB : null));
        $controller = new AiQueryController($service, $wegs, $this->wegAccess());
        $controller->setContainer($container);

        return $controller;
    }

    private function request(string $body, ?string $csrf = null): Request
    {
        $request = Request::create('/api/ai/query/ollama', 'POST', [], [], [], [], $body);
        if (null !== $csrf) {
            $request->headers->set('X-CSRF-Token', $csrf);
        }

        return $request;
    }

    private function weg(int $id = 11): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }

    private function wegAccess(): WegMembershipAccess
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('isActive')->willReturn(true);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $membership = new WegMembershipRecord($user, $this->weg(), [WegMembershipRole::Viewer]);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('activeForUser')->with($user)->willReturn([$membership]);

        return new WegMembershipAccess($security, $memberships);
    }
}
