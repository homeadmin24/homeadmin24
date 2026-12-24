<?php

declare(strict_types=1);

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Entity\Dokument;
use App\Entity\Weg;
use App\Repository\WegRepository;
use App\Security\WegMembershipAccess;
use App\Service\BankStatementParsingService;
use App\Service\CsvImportFileLocator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('/csv-import')]
class CsvImportController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SluggerInterface $slugger,
        private string $projectDir,
        private WegRepository $wegs,
        private WegMembershipAccess $wegAccess,
    ) {
    }

    #[Route('/', name: 'app_csv_import', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('csv_import/index.html.twig', [
            'wegs' => $this->wegs->findBy(['id' => $this->wegAccess->writableWegIds()], ['bezeichnung' => 'ASC']),
        ]);
    }

    #[Route('/upload', name: 'app_csv_upload', methods: ['POST'])]
    public function upload(Request $request, BankStatementParsingService $parsingService): Response
    {
        if (!$this->isCsrfTokenValid('csv_upload', $request->request->get('_token'))) {
            return $this->json(['error' => true, 'message' => 'Ungültiges CSRF-Token.'], 400);
        }

        $uploadedFile = $request->files->get('csv_file');
        if (!$uploadedFile instanceof UploadedFile) {
            return $this->json(['error' => true, 'message' => 'Keine Datei hochgeladen.'], 400);
        }
        $weg = $this->requestedWeg($request->request->get('weg_id'));
        if (null === $weg) {
            return $this->json(['error' => true, 'message' => 'Gültige WEG erforderlich.'], 400);
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);

        // Validate file type
        $mimeType = $uploadedFile->getMimeType();
        $allowedMimes = ['text/csv', 'text/plain', 'application/csv'];
        if (!\in_array($mimeType, $allowedMimes, true)) {
            return $this->json(['error' => true, 'message' => 'Nur CSV-Dateien sind erlaubt.'], 400);
        }

        $newFilename = null;
        $targetDirectory = $this->projectDir . '/data/dokumente/bank-statements';
        try {
            // Get file info before moving
            $originalName = $uploadedFile->getClientOriginalName();
            $fileSize = $uploadedFile->getSize();
            $originalFilename = pathinfo($originalName, \PATHINFO_FILENAME);
            $originalExtension = pathinfo($originalName, \PATHINFO_EXTENSION);
            if ('csv' !== mb_strtolower($originalExtension)) {
                return $this->json(['error' => true, 'message' => 'Nur CSV-Dateien sind erlaubt.'], 400);
            }

            // Generate safe filename
            $safeFilename = $this->slugger->slug($originalFilename);
            $newFilename = $safeFilename . '-' . uniqid() . '.' . mb_strtolower($originalExtension);

            // Ensure target directory exists
            if (!file_exists($targetDirectory)) {
                mkdir($targetDirectory, 0755, true);
            }

            // Move the file
            $uploadedFile->move($targetDirectory, $newFilename);

            // Create temporary document entity for parsing
            $dokument = new Dokument();
            $dokument->setDateiname($originalName);
            $dokument->setKategorie('bank-statements');
            $dokument->setDateipfad('bank-statements/' . $newFilename);
            $dokument->setDategroesse($fileSize);
            $dokument->setUploadDatum(new \DateTime());
            $dokument->setWeg($weg);

            // Parse CSV and return preview data
            $previewData = $parsingService->parseCSVPreview($dokument);
            $request->getSession()->set('csv_import_staged', [
                'filename' => $newFilename,
                'original_name' => $originalName,
                'sha256' => hash_file('sha256', CsvImportFileLocator::resolve($this->projectDir, $newFilename)),
                'weg_id' => $weg->getId(),
            ]);
            $previewData['filename'] = $newFilename;
            $previewData['originalName'] = $originalName;

            return $this->json($previewData);
        } catch (\DomainException $e) {
            if (\is_string($newFilename)) {
                $path = $targetDirectory . '/' . $newFilename;
                if (is_file($path) && !is_link($path)) {
                    unlink($path);
                }
            }

            return $this->json(['error' => true, 'message' => 'Passende Altzahlung ohne WEG-Zuordnung. Bitte zuerst zuordnen.'], 409);
        } catch (\Exception $e) {
            if (\is_string($newFilename)) {
                $path = $targetDirectory . '/' . $newFilename;
                if (is_file($path) && !is_link($path)) {
                    unlink($path);
                }
            }
            error_log('CSV Upload Error: ' . $e::class);

            return $this->json(['error' => true, 'message' => 'Fehler beim Verarbeiten der CSV.'], 500);
        }
    }

    #[Route('/import', name: 'app_csv_import_execute', methods: ['POST'])]
    public function import(Request $request, BankStatementParsingService $parsingService): Response
    {
        if (!$this->isCsrfTokenValid('csv_import', $request->request->get('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');

            return $this->redirectToRoute('app_csv_import');
        }

        $filename = $request->request->get('filename');
        $staged = $request->getSession()->get('csv_import_staged');
        if (!\is_string($filename) || !\is_array($staged) || ($staged['filename'] ?? null) !== $filename) {
            $this->addFlash('error', 'Keine Datei angegeben.');

            return $this->redirectToRoute('app_csv_import');
        }
        $weg = $this->requestedWeg($staged['weg_id'] ?? null);
        if (null === $weg) {
            $this->addFlash('error', 'Die WEG-Zuordnung der CSV fehlt. Bitte Datei erneut hochladen.');

            return $this->redirectToRoute('app_csv_import');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);

        try {
            $path = CsvImportFileLocator::resolve($this->projectDir, $filename);
            if (!\is_string($staged['sha256'] ?? null)
                || !hash_equals($staged['sha256'], hash_file('sha256', $path))) {
                throw new \InvalidArgumentException('CSV-Datei wurde seit der Vorschau geändert.');
            }
            // Create and save document entity
            $dokument = new Dokument();
            $dokument->setDateiname($staged['original_name']);
            $dokument->setKategorie('bank-statements');
            $dokument->setDateipfad('bank-statements/' . $filename);
            $dokument->setDategroesse(filesize($path));
            $dokument->setUploadDatum(new \DateTime());
            $dokument->setBeschreibung('CSV Import - ' . date('d.m.Y H:i'));
            $dokument->setWeg($weg);

            // Import transactions
            $options = [
                'import_mode' => $request->request->get('import_mode', 'all'),
                'create_providers' => $request->request->getBoolean('create_providers', true),
            ];

            $result = $this->entityManager->wrapInTransaction(static function (EntityManagerInterface $manager) use ($dokument, $parsingService, $options): array {
                $manager->persist($dokument);
                $result = $parsingService->importTransactions($dokument, $options);
                $dokument->setBeschreibung($dokument->getBeschreibung() . "\n[Importiert: " . date('d.m.Y H:i') .
                    " - {$result['imported']} Zahlungen, {$result['skipped']} Duplikate, {$result['newProviders']} neue Dienstleister, {$result['categorized']} kategorisiert]");

                return $result;
            });
            $request->getSession()->remove('csv_import_staged');

            $successMessage = \sprintf(
                'CSV erfolgreich importiert: %d neue Zahlungen erstellt, %d Duplikate übersprungen, %d neue Dienstleister angelegt.',
                $result['imported'],
                $result['skipped'],
                $result['newProviders']
            );

            if ($result['categorized'] > 0) {
                $successMessage .= \sprintf(' %d Zahlungen wurden automatisch kategorisiert.', $result['categorized']);
            }

            if ($result['uncategorized'] > 0) {
                $this->addFlash('warning', \sprintf(
                    '%d Zahlungen konnten nicht automatisch kategorisiert werden. Bitte kategorisieren Sie diese manuell.',
                    $result['uncategorized']
                ));
            }

            $this->addFlash('success', $successMessage);

            return $this->redirectToRoute('app_zahlung_index');
        } catch (\Exception $e) {
            $this->addFlash('error', 'CSV-Import fehlgeschlagen. Bitte Datei erneut hochladen und Vorschau prüfen.');

            return $this->redirectToRoute('app_csv_import');
        }
    }

    private function requestedWeg(mixed $value): ?Weg
    {
        if (!\is_int($value) && !\is_string($value)) {
            return null;
        }
        $id = filter_var($value, \FILTER_VALIDATE_INT);

        return false === $id || $id <= 0 ? null : $this->wegs->find($id);
    }
}
