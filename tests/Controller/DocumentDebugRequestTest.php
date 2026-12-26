<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\DokumentController;
use App\Entity\Dokument;
use App\Repository\DokumentRepository;
use App\Service\AI\DocIntelProvider;
use App\Service\Hga\HgaQualityCheckService;
use App\Service\PdfRenderService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class DocumentDebugRequestTest extends TestCase
{
    public function testLegacyFullGetOnlyShowsPromptAndDoesNotCallAi(): void
    {
        $document = (new Dokument())->setKategorie('hausgeldabrechnung');
        $repo = $this->createMock(DokumentRepository::class);
        $repo->method('find')->willReturn($document);
        $service = $this->createMock(HgaQualityCheckService::class);
        $service->expects($this->never())->method('runQualityChecks');
        $service->method('getDebugPrompt')->willReturn('<synthetic prompt>');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('getToken')->willReturn(new CsrfToken('hga_quality_debug_7', 'synthetic-token'));
        $controller = new DokumentController();

        $response = $controller->qualityCheckDebug(7, Request::create('/dokument/7/quality-check-debug?full=1&provider=claude'), $repo, $service, $tokens);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('&lt;synthetic prompt&gt;', (string) $response->getContent());
        self::assertStringContainsString('method="post"', (string) $response->getContent());
    }

    public function testInvalidPostTokenCannotCallAiOrPdfRendering(): void
    {
        $document = (new Dokument())->setKategorie('hausgeldabrechnung');
        $repo = $this->createMock(DokumentRepository::class);
        $repo->method('find')->willReturn($document);
        $service = $this->createMock(HgaQualityCheckService::class);
        $service->expects($this->never())->method('runQualityChecks');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(false);
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $controller = new DokumentController();
        $controller->setContainer($container);

        $quality = $controller->qualityCheckDebug(7, Request::create('/dokument/7/quality-check-debug', 'POST', ['_token' => 'bad']), $repo, $service, $tokens);
        self::assertSame(403, $quality->getStatusCode());

        $provider = $this->createMock(DocIntelProvider::class);
        $provider->expects($this->never())->method('isAvailable');
        $provider->expects($this->never())->method('extractInvoiceDataFromImages');
        $renderer = $this->createMock(PdfRenderService::class);
        $renderer->expects($this->never())->method('renderToImages');
        $docIntel = $controller->docIntelDebug(7, Request::create('/dokument/7/docintel-debug', 'POST', ['_token' => 'bad']), $repo, $provider, $renderer, $tokens);
        self::assertSame(403, $docIntel->getStatusCode());
    }

    public function testValidDebugPostCallsChosenProviderAndEscapesReturnedHtml(): void
    {
        $document = (new Dokument())->setKategorie('hausgeldabrechnung');
        $repo = $this->createMock(DokumentRepository::class);
        $repo->method('find')->willReturn($document);
        $service = $this->createMock(HgaQualityCheckService::class);
        $service->expects($this->once())->method('runQualityChecks')
            ->with($document, 'claude', true)
            ->willReturn(['finding' => '<script>synthetic</script>']);
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(true);
        $container = new Container();
        $container->set('security.csrf.token_manager', $tokens);
        $controller = new DokumentController();
        $controller->setContainer($container);

        $response = $controller->qualityCheckDebug(7, Request::create('/dokument/7/quality-check-debug', 'POST', [
            '_token' => 'synthetic-token',
            'provider' => 'claude',
        ]), $repo, $service, $tokens);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('<script>', (string) $response->getContent());
        self::assertStringContainsString('&lt;script&gt;', (string) $response->getContent());
    }

    public function testDocIntelGetDoesNotRenderOrCallProvider(): void
    {
        $repo = $this->createMock(DokumentRepository::class);
        $repo->method('find')->willReturn(new Dokument());
        $provider = $this->createMock(DocIntelProvider::class);
        $provider->expects($this->never())->method('isAvailable');
        $renderer = $this->createMock(PdfRenderService::class);
        $renderer->expects($this->never())->method('renderToImages');
        $tokens = $this->createMock(CsrfTokenManagerInterface::class);
        $tokens->method('getToken')->willReturn(new CsrfToken('docintel_debug_7', 'synthetic-token'));

        $controller = new DokumentController();
        $controller->setContainer(new Container());
        $response = $controller->docIntelDebug(7, Request::create('/dokument/7/docintel-debug'), $repo, $provider, $renderer, $tokens);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('erfordert POST', (string) $response->getContent());
    }

    public function testValidDocIntelPostStillRunsExistingPipeline(): void
    {
        $root = sys_get_temp_dir() . '/ha24-docintel-debug-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root . '/data/dokumente/rechnungen', 0700, true));
        $file = $root . '/data/dokumente/rechnungen/synthetic.pdf';
        file_put_contents($file, '%PDF-synthetic');
        try {
            $repo = $this->createMock(DokumentRepository::class);
            $repo->method('find')->willReturn((new Dokument())->setDateipfad('rechnungen/synthetic.pdf'));
            $provider = $this->createMock(DocIntelProvider::class);
            $provider->method('isAvailable')->willReturn(true);
            $provider->expects($this->once())->method('extractInvoiceDataFromImages')
                ->with(['/synthetic/page.png'], null, true)
                ->willReturn(['rechnungsnummer' => 'SYNTHETIC-1']);
            $renderer = $this->createMock(PdfRenderService::class);
            $renderer->expects($this->once())->method('renderToImages')->with(realpath($file))->willReturn(['/synthetic/page.png']);
            $renderer->expects($this->once())->method('cleanup')->with(['/synthetic/page.png']);
            $tokens = $this->createMock(CsrfTokenManagerInterface::class);
            $tokens->method('isTokenValid')->willReturn(true);
            $container = new Container();
            $container->set('security.csrf.token_manager', $tokens);
            $container->set('parameter_bag', new ParameterBag(['kernel.project_dir' => $root]));
            $controller = new DokumentController();
            $controller->setContainer($container);

            $response = $controller->docIntelDebug(7, Request::create('/dokument/7/docintel-debug', 'POST', ['_token' => 'synthetic-token']), $repo, $provider, $renderer, $tokens);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['rechnungsnummer' => 'SYNTHETIC-1'], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
        } finally {
            unlink($file);
            rmdir($root . '/data/dokumente/rechnungen');
            rmdir($root . '/data/dokumente');
            rmdir($root . '/data');
            rmdir($root);
        }
    }
}
