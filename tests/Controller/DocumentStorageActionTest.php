<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\DokumentController;
use App\Entity\Dokument;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class DocumentStorageActionTest extends TestCase
{
    public function testUnsafeStoredPathStopsDeleteBeforeDatabaseMutation(): void
    {
        $document = (new Dokument())->setDateipfad('../../outside/synthetic.pdf');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('createQueryBuilder');
        $em->expects($this->never())->method('remove');
        $em->expects($this->never())->method('flush');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(true);
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $container->set('parameter_bag', new ParameterBag(['kernel.project_dir' => '/synthetic']));
        $controller = new DokumentController();
        $controller->setContainer($container);

        $this->expectException(\InvalidArgumentException::class);
        $controller->delete(Request::create('/dokument/5', 'POST', ['_token' => 'synthetic-token']), $document, $em);
    }

    public function testUnsafeStoredPathCannotBeDownloaded(): void
    {
        $document = (new Dokument())->setDateipfad('../outside/synthetic.pdf');
        $container = new Container();
        $container->set('parameter_bag', new ParameterBag(['kernel.project_dir' => '/synthetic']));
        $controller = new DokumentController();
        $controller->setContainer($container);

        $this->expectException(\InvalidArgumentException::class);
        $controller->download($document);
    }
}
