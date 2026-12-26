<?php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Dokument;
use App\Entity\HgaQualityFeedback;
use App\Form\DokumentType;
use App\Repository\DokumentRepository;
use App\Repository\WegEinheitRepository;
use App\Repository\WegRepository;
use App\Security\DokumentWegVoter;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use App\Service\AI\DocIntelProvider;
use App\Service\DocumentStoragePath;
use App\Service\Hga\HgaQualityCheckService;
use App\Service\InvoiceProcessingService;
use App\Service\PdfRenderService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('/dokument')]
class DokumentController extends AbstractController
{
    #[Route('/', name: 'app_dokument_index', methods: ['GET'])]
    public function index(Request $request, DokumentRepository $dokumentRepository, WegMembershipAccess $wegAccess, WegRepository $wegRepository): Response
    {
        $kategorie = $request->query->get('kategorie');
        $wegIds = $wegAccess->readableWegIds();
        $wegs = [] === $wegIds ? [] : $wegRepository->findBy(['id' => $wegIds]);

        $dokumente = [];
        $kategorieOptions = [];
        if ([] !== $wegs) {
            $queryBuilder = $dokumentRepository->createQueryBuilder('d')
                ->where('d.weg IN (:wegs)')
                ->setParameter('wegs', $wegs)
                ->orderBy('d.uploadDatum', 'DESC');

            if ($kategorie) {
                $queryBuilder->andWhere('d.kategorie = :kategorie')
                            ->setParameter('kategorie', $kategorie);
            }

            $dokumente = $queryBuilder->getQuery()->getResult();

            $rows = $dokumentRepository->createQueryBuilder('d')
                ->select('DISTINCT d.kategorie')
                ->where('d.kategorie IS NOT NULL')
                ->andWhere('d.weg IN (:wegs)')
                ->setParameter('wegs', $wegs)
                ->orderBy('d.kategorie', 'ASC')
                ->getQuery()->getScalarResult();
            $kategorieOptions = array_column($rows, 'kategorie');
        }

        return $this->render('dokument/index.html.twig', [
            'dokumente' => $dokumente,
            'kategorieOptions' => $kategorieOptions,
            'selectedKategorie' => $kategorie,
        ]);
    }

    #[Route('/new', name: 'app_dokument_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, InvoiceProcessingService $invoiceProcessor, WegMembershipAccess $wegAccess, LegacyWegAccess $legacyAccess): Response
    {
        $dokument = new Dokument();

        // Pre-fill category from query parameter
        $kategorie = $request->query->get('kategorie');
        if (\is_string($kategorie) && \in_array($kategorie, ['rechnungen', 'bank-statements', 'vertraege', 'protokolle', 'uploads'], true)) {
            $dokument->setKategorie($kategorie);
        }

        $form = $this->createForm(DokumentType::class, $dokument);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $weg = $dokument->getWeg();
            if (null === $weg) {
                throw $this->createAccessDeniedException('WEG required');
            }
            $wegAccess->assertAllowed($weg, AccountingPermission::Write);
            if (null !== $dokument->getRechnung()) {
                $invoiceWeg = $legacyAccess->assertAllowed(LegacyWegSource::Rechnung, $dokument->getRechnung()->getId(), AccountingPermission::Read);
                if ($invoiceWeg->getId() !== $weg->getId()) {
                    throw $this->createAccessDeniedException('Invoice belongs to another WEG');
                }
            }
            $uploadedFile = $form->get('datei')->getData();

            if ($uploadedFile instanceof UploadedFile) {
                $originalFilename = pathinfo($uploadedFile->getClientOriginalName(), \PATHINFO_FILENAME);
                $originalExtension = pathinfo($uploadedFile->getClientOriginalName(), \PATHINFO_EXTENSION);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename . '-' . uniqid() . '.' . mb_strtolower($originalExtension);

                $kategorie = $dokument->getKategorie() ?: 'uploads';
                $uploadPath = DocumentStoragePath::uploadDirectory($this->getParameter('kernel.project_dir'), $kategorie);

                // Get file metadata before moving the file
                $originalName = $uploadedFile->getClientOriginalName();
                $mimeType = $uploadedFile->getClientMimeType();
                $fileSize = $uploadedFile->getSize();

                try {
                    $uploadedFile->move($uploadPath, $newFilename);

                    // Set metadata after successful move
                    $dokument->setDateiname($originalName);
                    $dokument->setDateipfad($kategorie . '/' . $newFilename);
                    $dokument->setDateityp($mimeType);
                    $dokument->setDategroesse($fileSize);
                } catch (FileException $e) {
                    $this->addFlash('error', 'Fehler beim Hochladen der Datei.');

                    return $this->redirectToRoute('app_dokument_index');
                }
            }

            $entityManager->persist($dokument);
            $entityManager->flush();

            $this->addFlash('success', 'Dokument wurde erfolgreich hochgeladen.');

            if ($request->query->get('modal')) {
                return new Response('', 204);
            }

            return $this->redirectToRoute('app_dokument_index');
        }

        if ($request->query->get('modal')) {
            return $this->render('dokument/new.html.twig', [
                'dokument' => $dokument,
                'form' => $form,
            ]);
        }

        // Full page template for direct access
        return $this->render('dokument/new_page.html.twig', [
            'dokument' => $dokument,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_dokument_show', methods: ['GET'])]
    #[IsGranted(DokumentWegVoter::READ, subject: 'request')]
    public function show(Dokument $dokument, Request $request): Response
    {
        if ($request->query->get('modal')) {
            return $this->render('dokument/show.html.twig', [
                'dokument' => $dokument,
            ]);
        }

        // Full page template for direct access
        return $this->render('dokument/show_page.html.twig', [
            'dokument' => $dokument,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_dokument_edit', methods: ['GET', 'POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function edit(Request $request, Dokument $dokument, EntityManagerInterface $entityManager, WegMembershipAccess $wegAccess, LegacyWegAccess $legacyAccess): Response
    {
        $form = $this->createForm(DokumentType::class, $dokument, ['edit_mode' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $weg = $dokument->getWeg();
            if (null === $weg) {
                throw $this->createAccessDeniedException('WEG required');
            }
            $wegAccess->assertAllowed($weg, AccountingPermission::Write);
            if (null !== $dokument->getRechnung()) {
                $invoiceWeg = $legacyAccess->assertAllowed(LegacyWegSource::Rechnung, $dokument->getRechnung()->getId(), AccountingPermission::Read);
                if ($invoiceWeg->getId() !== $weg->getId()) {
                    throw $this->createAccessDeniedException('Invoice belongs to another WEG');
                }
            }
            $entityManager->flush();

            $this->addFlash('success', 'Dokument wurde erfolgreich aktualisiert.');

            if ($request->query->get('modal')) {
                return new Response('', 204);
            }

            return $this->redirectToRoute('app_dokument_index');
        }

        if ($request->query->get('modal')) {
            return $this->render('dokument/edit.html.twig', [
                'dokument' => $dokument,
                'form' => $form,
            ]);
        }

        // Redirect to index if accessed directly (template removed)
        return $this->redirectToRoute('app_dokument_index');
    }

    #[Route('/{id}', name: 'app_dokument_delete', methods: ['POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function delete(Request $request, Dokument $dokument, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete', $request->request->get('_token'))) {
            $filePath = DocumentStoragePath::existingFile($this->getParameter('kernel.project_dir'), $dokument->getDateipfad());

            // Delete related HGA quality feedback entries first (to avoid foreign key constraint violation)
            $qb = $entityManager->createQueryBuilder();
            $qb->delete('App\Entity\HgaQualityFeedback', 'f')
                ->where('f.dokument = :dokument')
                ->setParameter('dokument', $dokument)
                ->getQuery()
                ->execute();

            // Delete physical file
            if (null !== $filePath) {
                unlink($filePath);
            }

            $entityManager->remove($dokument);
            $entityManager->flush();

            $this->addFlash('success', 'Dokument wurde erfolgreich gelöscht.');
        }

        return $this->redirectToRoute('app_dokument_index');
    }

    #[Route('/{id}/parse', name: 'app_dokument_parse', methods: ['POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function parse(Request $request, Dokument $dokument, InvoiceProcessingService $invoiceProcessor): Response
    {
        if (!$this->isCsrfTokenValid('parse', $request->request->get('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');

            return $this->redirectToRoute('app_dokument_show', ['id' => $dokument->getId()]);
        }

        try {
            $rechnung = $invoiceProcessor->processDocument($dokument);

            if ($rechnung) {
                $this->addFlash('success', \sprintf(
                    'Rechnung erfolgreich erstellt: %s (Betrag: %.2f €)',
                    $rechnung->getRechnungsnummer(),
                    $rechnung->getBetragMitSteuern()
                ));

                // Redirect to the Rechnung index page
                return $this->redirectToRoute('app_rechnung_index');
            }
            $this->addFlash('warning', 'Dokument konnte nicht als Rechnung verarbeitet werden.');
        } catch (\Exception) {
            $this->addFlash('error', 'Fehler beim Parsen des Dokuments. Bitte Eingaben und Parserkonfiguration prüfen.');
        }

        return $this->redirectToRoute('app_dokument_show', ['id' => $dokument->getId()]);
    }

    #[Route('/{id}/quality-check', name: 'app_dokument_quality_check', methods: ['POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function qualityCheck(
        int $id,
        Request $request,
        DokumentRepository $dokumentRepo,
        HgaQualityCheckService $qualityService,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('hga_quality_check', $request->request->get('_token'))) {
            return $this->json(['error' => 'Ungültiges CSRF-Token'], 403);
        }

        $dokument = $dokumentRepo->find($id);

        if (!$dokument) {
            return $this->json(['error' => 'Dokument nicht gefunden'], 404);
        }

        if (!$dokument->isHausgeldabrechnung()) {
            return $this->json(['error' => 'Kein HGA-Dokument'], 400);
        }

        $provider = $request->request->get('provider', 'ollama');

        if (!\in_array($provider, ['ollama', 'claude'], true)) {
            return $this->json(['error' => 'Ungültiger Provider'], 400);
        }

        try {
            $result = $qualityService->runQualityChecks(
                dokument: $dokument,
                provider: $provider,
                includeUserFeedback: true
            );

            return $this->json($result);
        } catch (\Exception $e) {
            return $this->json([
                'error' => 'Qualitätsprüfung fehlgeschlagen.',
            ], 500);
        }
    }

    #[Route('/{id}/quality-check-debug', name: 'app_dokument_quality_check_debug', methods: ['GET', 'POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function qualityCheckDebug(
        int $id,
        Request $request,
        DokumentRepository $dokumentRepo,
        HgaQualityCheckService $qualityService,
        CsrfTokenManagerInterface $csrfTokenManager,
    ): Response {
        $dokument = $dokumentRepo->find($id);

        if (!$dokument) {
            return new Response('Dokument nicht gefunden', 404);
        }

        if (!$dokument->isHausgeldabrechnung()) {
            return new Response('Kein HGA-Dokument', 400);
        }

        try {
            if ($request->isMethod('POST')) {
                if (!$this->isCsrfTokenValid('hga_quality_debug_' . $id, $request->request->get('_token'))) {
                    return new Response('Ungültiges CSRF-Token', 403);
                }
                $provider = $request->request->get('provider', 'ollama');
                if (!\in_array($provider, ['ollama', 'claude'], true)) {
                    return new Response('Ungültiger Provider', 400);
                }
                $result = $qualityService->runQualityChecks(
                    dokument: $dokument,
                    provider: $provider,
                    includeUserFeedback: true
                );

                return new Response(
                    '<h2>Full Quality Check Result</h2><pre>' . htmlspecialchars(json_encode($result, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '</pre>',
                    200,
                    ['Content-Type' => 'text/html; charset=utf-8']
                );
            }

            // GET is read-only, including requests carrying the old full=1 flag.
            $prompt = $qualityService->getDebugPrompt($dokument);
            $token = htmlspecialchars((string) $csrfTokenManager->getToken('hga_quality_debug_' . $id), \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
            $form = '<form method="post"><input type="hidden" name="_token" value="' . $token . '">'
                . '<select name="provider"><option value="ollama">Ollama</option><option value="claude">Claude</option></select>'
                . '<button type="submit">Vollständige Prüfung starten</button></form>';

            return new Response(
                $form . '<pre>' . htmlspecialchars($prompt, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '</pre>',
                200,
                ['Content-Type' => 'text/html; charset=utf-8']
            );
        } catch (\Exception $e) {
            return new Response('Qualitätsprüfung fehlgeschlagen.', 500);
        }
    }

    #[Route('/{id}/docintel-debug', name: 'app_dokument_docintel_debug', methods: ['GET', 'POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function docIntelDebug(
        int $id,
        Request $request,
        DokumentRepository $dokumentRepo,
        DocIntelProvider $docIntelProvider,
        PdfRenderService $pdfRenderService,
        CsrfTokenManagerInterface $csrfTokenManager,
    ): JsonResponse {
        $dokument = $dokumentRepo->find($id);

        if (!$dokument) {
            return $this->json(['error' => 'Dokument nicht gefunden'], 404);
        }

        if ($request->isMethod('GET')) {
            return $this->json([
                'message' => 'DocIntel-Debug erfordert POST mit CSRF-Token.',
                'csrf_token' => (string) $csrfTokenManager->getToken('docintel_debug_' . $id),
            ]);
        }

        if (!$this->isCsrfTokenValid('docintel_debug_' . $id, $request->request->get('_token'))) {
            return $this->json(['error' => 'Ungültiges CSRF-Token'], 403);
        }

        if (!$docIntelProvider->isAvailable()) {
            return $this->json(['error' => 'DocIntel ist nicht aktiviert'], 400);
        }

        try {
            $pdfPath = DocumentStoragePath::requireExistingFile($this->getParameter('kernel.project_dir'), $dokument->getDateipfad());
            $imagePaths = $pdfRenderService->renderToImages($pdfPath);
            try {
                $result = $docIntelProvider->extractInvoiceDataFromImages($imagePaths, null, true);
            } finally {
                $pdfRenderService->cleanup($imagePaths);
            }

            return $this->json($result);
        } catch (\Exception $e) {
            return $this->json([
                'error' => 'DocIntel-Debug fehlgeschlagen.',
            ], 500);
        }
    }

    #[Route('/{id}/quality-feedback', name: 'app_dokument_quality_feedback', methods: ['POST'])]
    #[IsGranted(DokumentWegVoter::WRITE, subject: 'request')]
    public function saveFeedback(
        int $id,
        Request $request,
        DokumentRepository $dokumentRepo,
        WegEinheitRepository $einheitRepo,
        EntityManagerInterface $em,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('hga_quality_check', $request->request->get('_token'))) {
            return $this->json(['error' => 'Ungültiges CSRF-Token'], 403);
        }

        $dokument = $dokumentRepo->find($id);

        if (!$dokument) {
            return $this->json(['error' => 'Dokument nicht gefunden'], 404);
        }

        // The unit number is only unique within a WEG.
        if (null === $dokument->getWeg() || null === $dokument->getEinheitNummer() || null === $dokument->getAbrechnungsJahr()) {
            return $this->json(['error' => 'WEG, Einheit oder Jahr im Dokument fehlt'], 422);
        }
        $einheit = $einheitRepo->findOneBy([
            'nummer' => $dokument->getEinheitNummer(),
            'weg' => $dokument->getWeg(),
        ]);

        if (!$einheit) {
            return $this->json(['error' => 'Einheit nicht gefunden'], 404);
        }

        $feedback = new HgaQualityFeedback();
        $feedback->setDokument($dokument);
        $feedback->setEinheit($einheit);
        $feedback->setYear($dokument->getAbrechnungsJahr());
        $feedback->setAiProvider($request->request->get('ai_provider'));

        // Handle AI result (might be JSON string or array)
        $aiResult = $request->request->get('ai_result');
        if (\is_string($aiResult)) {
            $aiResult = json_decode($aiResult, true);
        }
        $feedback->setAiResult($aiResult);

        $feedback->setUserFeedbackType($request->request->get('type'));
        $feedback->setUserDescription($request->request->get('description'));

        // Handle helpful rating
        $helpfulRating = $request->request->get('helpful_rating');
        if (null !== $helpfulRating) {
            $feedback->setHelpfulRating((bool) $helpfulRating);
        }

        $em->persist($feedback);
        $em->flush();

        return $this->json(['success' => true, 'id' => $feedback->getId()]);
    }

    #[Route('/{id}/download', name: 'app_dokument_download', methods: ['GET'])]
    #[IsGranted(DokumentWegVoter::READ, subject: 'dokument')]
    public function download(Dokument $dokument): Response
    {
        $filePath = DocumentStoragePath::existingFile($this->getParameter('kernel.project_dir'), $dokument->getDateipfad());

        if (null === $filePath) {
            throw $this->createNotFoundException('Datei nicht gefunden.');
        }

        return $this->file($filePath, $dokument->getDateiname());
    }
}
