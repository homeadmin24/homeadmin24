<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\DokumentController;
use App\Entity\Dokument;
use App\Service\InvoiceProcessingService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class DocumentParserErrorTest extends TestCase
{
    public function testParserExceptionTextIsNotShownInFlashMessage(): void
    {
        $document = new Dokument();
        $processor = $this->createMock(InvoiceProcessingService::class);
        $processor->expects($this->once())->method('processDocument')
            ->with($document)->willThrowException(new \RuntimeException('SYNTHETIC_PRIVATE_DOCUMENT_CONTENT'));
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(true);
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/dokument/1');
        $request = Request::create('/dokument/1/parse', 'POST', ['_token' => 'synthetic-token']);
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $container->set('request_stack', $stack);
        $container->set('router', $router);
        $controller = new DokumentController();
        $controller->setContainer($container);

        $response = $controller->parse($request, $document, $processor);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/dokument/1', $response->headers->get('Location'));
        self::assertSame([
            'Fehler beim Parsen des Dokuments. Bitte Eingaben und Parserkonfiguration prüfen.',
        ], $session->getFlashBag()->get('error'));
    }
}
