<?php

declare(strict_types=1);

namespace App\Tests\Service\Hga\Report;

use App\Entity\WegEinheit;
use App\Service\Hga\HgaServiceInterface;
use App\Service\Hga\Report\PdfReportGenerator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Twig\Environment;

final class PdfReportGeneratorTest extends TestCase
{
    public function testLegacyFooterAndReportDataRemainUnchangedWithoutChrome(): void
    {
        $unit = new WegEinheit();
        $data = ['year' => 2025, 'einheit' => ['nummer' => '0001'], 'total' => '100.00'];
        $hga = $this->createMock(HgaServiceInterface::class);
        $hga->expects($this->once())->method('generateReportData')->with($unit, 2025, 'eigentuemer')->willReturn($data);
        $twig = $this->createMock(Environment::class);
        $twig->expects($this->once())->method('render')->with('hga/pdf_report.html.twig', $this->callback(
            static fn (array $parameters): bool => $parameters['data'] === $data && 'chrome' === $parameters['renderer']
        ))->willReturn('<html>Synthetic statement</html>');
        $process = $this->createMock(Process::class);
        $process->expects($this->once())->method('setEnv')->with($this->callback(
            static fn (array $env): bool => 'Hausgeldabrechnung  -' === $env['HGA_PDF_FOOTER_TEXT']
        ))->willReturnSelf();
        $process->expects($this->once())->method('run')->willReturn(0);
        $process->method('isSuccessful')->willReturn(true);
        $generator = new class($hga, $twig, '/synthetic-project', $process) extends PdfReportGenerator {
            public function __construct(HgaServiceInterface $hga, Environment $twig, string $projectDir, private Process $fakeProcess)
            {
                parent::__construct($hga, $twig, $projectDir);
            }

            protected function createRendererProcess(array $arguments): Process
            {
                $path = $arguments[\count($arguments) - 1];
                file_put_contents($path, '%PDF-synthetic');

                return $this->fakeProcess;
            }
        };
        $this->assertSame('%PDF-synthetic', $generator->generateReport($unit, 2025));
    }
}
