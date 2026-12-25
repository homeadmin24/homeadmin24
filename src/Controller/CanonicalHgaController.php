<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Service\Accounting\CanonicalHgaReportService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class CanonicalHgaController extends AbstractController
{
    public function __construct(private EntityManagerInterface $entityManager, private CanonicalHgaReportService $reports)
    {
    }

    #[Route('/abrechnung/accounting/{snapshotId}/{nummer}', name: 'accounting_hga_preview', requirements: ['snapshotId' => '\d+', 'nummer' => '\d+'], methods: ['GET'])]
    public function preview(int $snapshotId, string $nummer): Response
    {
        return $this->report($snapshotId, $nummer, 'eigentuemer', 'hga/pdf_report.html.twig');
    }

    #[Route('/abrechnung/accounting/{snapshotId}/{nummer}/mieter', name: 'accounting_hga_preview_mieter', requirements: ['snapshotId' => '\d+', 'nummer' => '\d+'], methods: ['GET'])]
    public function previewMieter(int $snapshotId, string $nummer): Response
    {
        return $this->report($snapshotId, $nummer, 'mieter', 'hga/pdf_report_mieter.html.twig');
    }

    private function report(int $snapshotId, string $nummer, string $reportType, string $template): Response
    {
        $snapshot = $this->entityManager->find(AccountingHgaInputSnapshot::class, $snapshotId);
        if (!$snapshot instanceof AccountingHgaInputSnapshot) {
            throw $this->createNotFoundException('Abrechnungsversion nicht gefunden.');
        }
        $result = $this->reports->generate($snapshot, $reportType);
        $report = $result['reports'][$nummer] ?? null;
        if (!\is_array($report)) {
            throw $this->createNotFoundException('Einheit in dieser Abrechnungsversion nicht gefunden.');
        }
        $response = $this->render($template, ['data' => $report, 'generatedAt' => $snapshot->getCreatedAt(), 'previewMode' => true, 'accountingDraft' => true]);
        $response->headers->set('X-Accounting-Input-SHA256', $snapshot->getSha256());
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
