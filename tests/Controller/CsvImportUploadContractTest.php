<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\CsvImportController;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use App\Security\WegMembershipAccess;
use App\Service\BankStatementParsingService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

final class CsvImportUploadContractTest extends TestCase
{
    public function testImportRejectsFilenameNotStagedInSessionBeforeAnyWrite(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->never())->method('flush');
        $parser = $this->createMock(BankStatementParsingService::class);
        $parser->expects($this->never())->method('importTransactions');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(true);
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->expects($this->once())->method('generate')->with('app_csv_import')->willReturn('/csv-import/');
        $request = Request::create('/csv-import/import', 'POST', [
            '_token' => 'synthetic-token',
            'filename' => 'another-upload.csv',
        ]);
        $session = new Session(new MockArraySessionStorage());
        $session->set('csv_import_staged', ['filename' => 'own-upload.csv']);
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $container->set('request_stack', $stack);
        $container->set('router', $router);
        $controller = $this->controller($entityManager);
        $controller->setContainer($container);

        $response = $controller->import($request, $parser);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/csv-import/', $response->headers->get('Location'));
        self::assertSame('own-upload.csv', $session->get('csv_import_staged')['filename']);
    }

    /** @dataProvider csrfCases */
    public function testMissingFileAndInvalidCsrfFailWithoutParsingOrWrites(bool $validCsrf, string $message): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->never())->method('flush');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->expects($this->once())->method('isTokenValid')
            ->with($this->callback(static fn (CsrfToken $token): bool => 'csv_upload' === $token->getId() && 'synthetic-token' === $token->getValue()))
            ->willReturn($validCsrf);
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $controller = $this->controller($entityManager);
        $controller->setContainer($container);
        $parser = $this->createMock(BankStatementParsingService::class);
        $parser->expects($this->never())->method('parseCSVPreview');
        $request = Request::create('/csv/upload', 'POST', ['_token' => 'synthetic-token']);

        $response = $controller->upload($request, $parser);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['error' => true, 'message' => $message], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{bool, string}> */
    public static function csrfCases(): iterable
    {
        yield 'missing upload' => [true, 'Keine Datei hochgeladen.'];
        yield 'invalid token' => [false, 'Ungültiges CSRF-Token.'];
    }

    private function controller(EntityManagerInterface $entityManager): CsvImportController
    {
        $access = new WegMembershipAccess(
            $this->createMock(Security::class),
            $this->createMock(WegMembershipRecordRepository::class),
        );

        return new CsvImportController($entityManager, new AsciiSlugger(), \dirname(__DIR__, 2), $this->createMock(WegRepository::class), $access);
    }
}
