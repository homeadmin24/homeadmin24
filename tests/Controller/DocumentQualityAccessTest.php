<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\DokumentController;
use App\Entity\Dokument;
use App\Entity\HgaQualityFeedback;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Repository\DokumentRepository;
use App\Repository\WegEinheitRepository;
use App\Service\Hga\HgaQualityCheckService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class DocumentQualityAccessTest extends TestCase
{
    public function testMissingCsrfCannotCallQualityProviderOrPersistFeedback(): void
    {
        $repo = $this->createMock(DokumentRepository::class);
        $repo->expects($this->never())->method('find');
        $units = $this->createMock(WegEinheitRepository::class);
        $units->expects($this->never())->method('findOneBy');
        $service = $this->createMock(HgaQualityCheckService::class);
        $service->expects($this->never())->method('runQualityChecks');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('persist');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(false);
        $controller = $this->controller($tokens);
        $request = Request::create('/dokument/5/quality-check', 'POST');

        self::assertSame(403, $controller->qualityCheck(5, $request, $repo, $service)->getStatusCode());
        self::assertSame(403, $controller->saveFeedback(5, $request, $repo, $units, $em)->getStatusCode());
    }

    public function testFeedbackUnitLookupIncludesDocumentWeg(): void
    {
        $weg = new Weg();
        $document = (new Dokument())->setWeg($weg)->setEinheitNummer('0001')->setAbrechnungsJahr(2025);
        $unit = (new WegEinheit())->setWeg($weg)->setNummer('0001');
        $repo = $this->createMock(DokumentRepository::class);
        $repo->method('find')->willReturn($document);
        $units = $this->createMock(WegEinheitRepository::class);
        $units->expects($this->once())->method('findOneBy')
            ->with(['nummer' => '0001', 'weg' => $weg])
            ->willReturn($unit);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist')->with($this->callback(
            static fn (HgaQualityFeedback $feedback): bool => $feedback->getDokument() === $document && $feedback->getEinheit() === $unit
        ));
        $em->expects($this->once())->method('flush');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(true);

        $response = $this->controller($tokens)->saveFeedback(5, Request::create('/dokument/5/quality-feedback', 'POST', [
            '_token' => 'synthetic-token',
            'ai_provider' => 'ollama',
            'type' => 'rating',
            'ai_result' => '{}',
        ]), $repo, $units, $em);
        self::assertSame(200, $response->getStatusCode());
    }

    private function controller(CsrfTokenManagerInterface $tokens): DokumentController
    {
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $controller = new DokumentController();
        $controller->setContainer($container);

        return $controller;
    }
}
