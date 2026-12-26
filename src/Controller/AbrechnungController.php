<?php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Entity\Dokument;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegKontostand;
use App\Entity\WegWirtschaftsplanConfig;
use App\Form\AbrechnungGenerateType;
use App\Form\WegKontostandType;
use App\Repository\WegEinheitRepository;
use App\Repository\WegKontostandRepository;
use App\Repository\WegRepository;
use App\Repository\WegWirtschaftsplanConfigRepository;
use App\Security\WegMembershipAccess;
use App\Service\Hga\HgaServiceInterface;
use App\Service\Hga\Report\PdfReportGenerator;
use App\Service\SystemConfigService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/abrechnung')]
class AbrechnungController extends AbstractController
{
    public function __construct(
        private HgaServiceInterface $hgaService,
        private PdfReportGenerator $pdfReportGenerator,
        private EntityManagerInterface $entityManager,
        private WegRepository $wegRepository,
        private WegEinheitRepository $wegEinheitRepository,
        private WegKontostandRepository $wegKontostandRepository,
        private WegWirtschaftsplanConfigRepository $wirtschaftsplanConfigRepository,
        private WegMembershipAccess $wegAccess,
    ) {
    }

    #[Route('/', name: 'app_abrechnung_index')]
    public function index(Request $request, SystemConfigService $systemConfigService): Response
    {
        $form = $this->createForm(AbrechnungGenerateType::class);
        $form->handleRequest($request);

        $generatedFiles = [];
        $errors = [];

        if ($form->isSubmitted()) {
            // Debug form submission
            if (!$form->isValid()) {
                $errors = [];
                foreach ($form->getErrors(true) as $error) {
                    if ($error instanceof \Symfony\Component\Form\FormError) {
                        $errors[] = $error->getMessage();
                    }
                }
                foreach ($form->all() as $child) {
                    if (!$child->isValid()) {
                        foreach ($child->getErrors() as $error) {
                            if ($error instanceof \Symfony\Component\Form\FormError) {
                                $errors[] = $child->getName() . ': ' . $error->getMessage();
                            }
                        }
                    }
                }
                $this->addFlash('error', 'Form validation errors: ' . implode(', ', $errors));
                $this->addFlash('error', 'Form data: ' . json_encode($request->request->all()));

                return $this->redirectToRoute('app_abrechnung_index');
            }
            $data = $form->getData();
            $weg = $data['weg'];
            $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
            $jahr = $data['jahr'];
            $format = 'pdf';

            // Get einheiten from request data since it's unmapped
            $einheitenIds = $request->request->all('abrechnung_generate')['einheiten'] ?? [];
            $einheiten = [];
            foreach ($einheitenIds as $einheitId) {
                $einheit = $this->wegEinheitRepository->find($einheitId);
                if ($einheit) {
                    if ($einheit->getWeg()?->getId() !== $weg->getId()) {
                        throw $this->createAccessDeniedException('Unit belongs to another WEG');
                    }
                    $einheiten[] = $einheit;
                }
            }

            try {
                $generatedFiles = $this->generateAbrechnungen($weg, $jahr, $format, $einheiten);
                $this->addFlash('success', \sprintf(
                    '%d Hausgeldabrechnungen erfolgreich generiert!',
                    \count($generatedFiles)
                ));

                // Redirect to prevent form resubmission and satisfy Turbo
                return $this->redirectToRoute('app_abrechnung_index');
            } catch (\Exception $e) {
                $errors[] = 'Fehler bei der Generierung: ' . $e->getMessage();
                $this->addFlash('error', 'Fehler bei der Generierung der Abrechnungen.');

                // Redirect even on error to satisfy Turbo
                return $this->redirectToRoute('app_abrechnung_index');
            }
        }

        $hgaYear = (int) ($request->query->get('hga_year') ?: date('Y'));
        $configWeg = $this->wegRepository->find($request->query->getInt('weg'));
        if (null !== $configWeg) {
            $this->wegAccess->assertAllowed($configWeg, AccountingPermission::Read);
        }

        $readableWegs = $this->wegRepository->findBy(['id' => $this->wegAccess->readableWegIds()]);
        $wirtschaftsplanConfigs = $this->wirtschaftsplanConfigRepository->findBy(['weg' => $readableWegs], ['year' => 'DESC']);
        $wirtschaftsplanRows = [];
        foreach ($wirtschaftsplanConfigs as $config) {
            $wirtschaftsplanRows[] = [
                'id' => $config->getId(),
                'year' => $config->getYear(),
                'wegName' => $config->getWeg()->getBezeichnung(),
                'json' => json_encode($config->getData(), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE),
                'updatedAt' => $config->getUpdatedAt(),
                'createdAt' => $config->getCreatedAt(),
            ];
        }

        // Load all Kontostände for all WEGs
        $wegs = $readableWegs;
        $kontostaende = [];
        foreach ($wegs as $weg) {
            $kontostaendeForWeg = $this->wegKontostandRepository->findBy(
                ['weg' => $weg],
                ['year' => 'DESC']
            );
            foreach ($kontostaendeForWeg as $kontostand) {
                $kontostaende[] = $kontostand;
            }
        }

        // Create new Kontostand form
        $kontostandForm = $this->createForm(WegKontostandType::class);
        $kontostandForm->handleRequest($request);

        if ($kontostandForm->isSubmitted() && $kontostandForm->isValid()) {
            $kontostand = $kontostandForm->getData();
            $this->wegAccess->assertAllowed($kontostand->getWeg(), AccountingPermission::Write);
            $this->entityManager->persist($kontostand);
            $this->entityManager->flush();

            $this->addFlash('success', 'Kontostand erfolgreich gespeichert!');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'kontostaende']);
        }

        $kontostandEditForms = [];
        foreach ($kontostaende as $kontostand) {
            $editForm = $this->createForm(WegKontostandType::class, $kontostand, [
                'action' => $this->generateUrl('app_abrechnung_kontostand_edit', ['id' => $kontostand->getId()]),
                'method' => 'POST',
            ]);
            $kontostandEditForms[$kontostand->getId()] = $editForm->createView();
        }

        return $this->render('abrechnung/index.html.twig', [
            'form' => $form->createView(),
            'generatedFiles' => $generatedFiles,
            'errors' => $errors,
            'hgaYear' => $hgaYear,
            'hgaSectionHeadersJson' => json_encode(
                null === $configWeg ? [] : $systemConfigService->getArray('hga.weg.' . $configWeg->getId() . '.section_headers', []),
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE
            ),
            'hgaStandardTextsJson' => json_encode(
                null === $configWeg ? [] : $systemConfigService->getArray('hga.weg.' . $configWeg->getId() . '.standard_texts', []),
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE
            ),
            'kontostaende' => $kontostaende,
            'kontostandForm' => $kontostandForm,
            'kontostandEditForms' => $kontostandEditForms,
            'wirtschaftsplanRows' => $wirtschaftsplanRows,
            'configWeg' => $configWeg,
            'readableWegs' => $readableWegs,
            'writableWegs' => $this->wegRepository->findBy(['id' => $this->wegAccess->writableWegIds()], ['bezeichnung' => 'ASC']),
            'wirtschaftsplanTemplateJson' => json_encode([
                'bank_balances' => [],
                'planned_expenses' => [
                    'umlagefaehig' => [],
                    'nicht_umlagefaehig' => [],
                ],
                'planned_income' => [],
                'balance_overrides' => [],
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE),
        ]);
    }

    #[Route('/hga-config/update', name: 'app_abrechnung_hga_config_update', methods: ['POST'])]
    public function updateHgaConfig(
        Request $request,
        SystemConfigService $systemConfigService,
    ): Response {
        $tab = 'hga-config';
        if (!$this->isCsrfTokenValid('hga_config_update', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        $weg = $this->wegRepository->find($request->request->getInt('weg_id'));
        if (null === $weg) {
            throw $this->createAccessDeniedException('Explicit WEG required');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);

        try {
            $sectionHeaders = $this->decodeJson($request->request->get('hga_section_headers', ''));
            $standardTexts = $this->decodeJson($request->request->get('hga_standard_texts', ''));

            $prefix = 'hga.weg.' . $weg->getId();
            $systemConfigService->set($prefix . '.section_headers', $sectionHeaders, 'hausgeldabrechnung', 'HGA section headers');
            $systemConfigService->set($prefix . '.standard_texts', $standardTexts, 'hausgeldabrechnung', 'HGA standard texts');

            $systemConfigService->clearCache();
            $this->addFlash('success', 'HGA-Konfiguration gespeichert.');
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Ungültiges JSON: ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_abrechnung_index', [
            'tab' => $tab,
            'weg' => $weg->getId(),
        ]);
    }

    #[Route('/wirtschaftsplan-config/create', name: 'app_abrechnung_wirtschaftsplan_config_create', methods: ['POST'])]
    public function createWirtschaftsplanConfig(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('wirtschaftsplan_create', $request->request->get('_token'))) {
            $this->addFlash('error', 'Ungültiger Token.');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        $year = (int) $request->request->get('plan_year', 0);
        $jsonInput = (string) $request->request->get('plan_json', '');
        $weg = $this->wegRepository->find($request->request->getInt('weg_id'));
        if (null === $weg) {
            throw $this->createAccessDeniedException('Explicit WEG required');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);

        if ($year <= 0) {
            $this->addFlash('error', 'Bitte ein gültiges Plan-Jahr angeben.');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        if ($this->wirtschaftsplanConfigRepository->findOneBy(['weg' => $weg, 'year' => $year])) {
            $this->addFlash('error', 'Für dieses Plan-Jahr existiert bereits eine Konfiguration.');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        try {
            $data = $this->decodeJson($jsonInput);
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Ungültiges JSON: ' . $e->getMessage());

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        $config = new WegWirtschaftsplanConfig($weg, $year, $data);
        $this->entityManager->persist($config);
        $this->entityManager->flush();

        $this->addFlash('success', 'Wirtschaftsplan gespeichert.');

        return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
    }

    #[Route('/wirtschaftsplan-config/{id}/update', name: 'app_abrechnung_wirtschaftsplan_config_update', methods: ['POST'])]
    public function updateWirtschaftsplanConfig(Request $request, WegWirtschaftsplanConfig $config): Response
    {
        $this->wegAccess->assertAllowed($config->getWeg(), AccountingPermission::Write);
        if (!$this->isCsrfTokenValid('wirtschaftsplan_update' . $config->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Ungültiger Token.');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        $year = (int) $request->request->get('plan_year', 0);
        $jsonInput = (string) $request->request->get('plan_json', '');

        if ($year <= 0) {
            $this->addFlash('error', 'Bitte ein gültiges Plan-Jahr angeben.');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        $existing = $this->wirtschaftsplanConfigRepository->findOneBy(['weg' => $config->getWeg(), 'year' => $year]);
        if ($existing && $existing->getId() !== $config->getId()) {
            $this->addFlash('error', 'Für dieses Plan-Jahr existiert bereits eine andere Konfiguration.');

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        try {
            $data = $this->decodeJson($jsonInput);
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Ungültiges JSON: ' . $e->getMessage());

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
        }

        $config->setYear($year);
        $config->setData($data);
        $this->entityManager->flush();

        $this->addFlash('success', 'Wirtschaftsplan aktualisiert.');

        return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
    }

    #[Route('/wirtschaftsplan-config/{id}/delete', name: 'app_abrechnung_wirtschaftsplan_config_delete', methods: ['POST'])]
    public function deleteWirtschaftsplanConfig(Request $request, WegWirtschaftsplanConfig $config): Response
    {
        $this->wegAccess->assertAllowed($config->getWeg(), AccountingPermission::Write);
        if ($this->isCsrfTokenValid('wirtschaftsplan_delete' . $config->getId(), $request->request->get('_token'))) {
            $this->entityManager->remove($config);
            $this->entityManager->flush();
            $this->addFlash('success', 'Wirtschaftsplan gelöscht.');
        }

        return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'wirtschaftsplan']);
    }

    #[Route('/vermoegen-config/update', name: 'app_abrechnung_vermoegen_config_update', methods: ['POST'])]
    public function updateVermoegenConfig(
        Request $request,
    ): Response {
        $tab = 'vermoegen-config';
        $year = (int) $request->request->get('hga_year', date('Y'));
        if (!$this->isCsrfTokenValid('vermoegen_config_update', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token');
        }
        $weg = $this->wegRepository->find($request->request->getInt('weg_id'));
        if (null === $weg) {
            throw $this->createAccessDeniedException('Explicit WEG required');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        $config = $this->wirtschaftsplanConfigRepository->findOneBy(['weg' => $weg, 'year' => $year]);
        if (null === $config) {
            throw $this->createAccessDeniedException('WEG economic plan required');
        }

        try {
            $rows = $request->request->all('vermoegen_rows');
            $bankBalancesInput = $request->request->all('bank_balances');

            $balanceOverrides = [];
            foreach ($rows as $row) {
                $rowYear = mb_trim((string) ($row['year'] ?? ''));
                if ('' === $rowYear) {
                    continue;
                }

                $parsedYear = (int) $rowYear;
                if ($parsedYear <= 0) {
                    continue;
                }

                $hausgeldStart = $this->normalizeAmount($row['hausgeld_start'] ?? null);
                $hausgeldEnd = $this->normalizeAmount($row['hausgeld_end'] ?? null);
                $ruecklagenStart = $this->normalizeAmount($row['ruecklagen_start'] ?? null);
                $ruecklagenEnd = $this->normalizeAmount($row['ruecklagen_end'] ?? null);

                if (null === $hausgeldStart && null === $hausgeldEnd && null === $ruecklagenStart && null === $ruecklagenEnd) {
                    continue;
                }

                $balanceOverrides[(string) $parsedYear] = [
                    'hausgeld' => [
                        'start' => $hausgeldStart,
                        'end' => $hausgeldEnd,
                    ],
                    'ruecklagen' => [
                        'start' => $ruecklagenStart,
                        'end' => $ruecklagenEnd,
                    ],
                ];
            }

            $bankBalances = [
                'balance_date' => mb_trim((string) ($bankBalancesInput['balance_date'] ?? '')),
                'hausgeld_konto' => $this->normalizeAmount($bankBalancesInput['hausgeld_konto'] ?? null),
                'ruecklagen_konto' => $this->normalizeAmount($bankBalancesInput['ruecklagen_konto'] ?? null),
            ];
            $data = $config->getData();
            $data['bank_balances'] = $bankBalances;
            $data['balance_overrides'] = $balanceOverrides;
            $config->setData($data);
            $this->entityManager->flush();
            $this->addFlash('success', 'Vermoegen-Konfiguration gespeichert.');
        } catch (\Throwable $e) {
            $this->addFlash('error', 'Vermoegen-Konfiguration ungültig: ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_abrechnung_index', [
            'tab' => $tab,
            'hga_year' => $year,
            'weg' => $weg->getId(),
        ]);
    }

    #[Route('/einheiten/{wegId}', name: 'app_abrechnung_einheiten', methods: ['GET'])]
    public function getEinheiten(int $wegId): JsonResponse
    {
        $weg = $this->wegRepository->find($wegId);
        if (!$weg) {
            return new JsonResponse(['error' => 'WEG nicht gefunden'], 404);
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Read);

        $einheiten = $this->wegEinheitRepository->findBy(['weg' => $weg], ['nummer' => 'ASC']);

        $result = [];
        foreach ($einheiten as $einheit) {
            $result[] = [
                'id' => $einheit->getId(),
                'nummer' => $einheit->getNummer(),
                'bezeichnung' => $einheit->getBezeichnung(),
                'miteigentuemer' => $einheit->getMiteigentuemer(),
            ];
        }

        return new JsonResponse(['einheiten' => $result]);
    }

    #[Route('/{year}/preview/{unitNumber}', name: 'app_abrechnung_preview', methods: ['GET'])]
    public function preview(Request $request, int $year, string $unitNumber): Response
    {
        $weg = $this->wegRepository->find($request->query->getInt('weg'));
        if (null === $weg) {
            throw $this->createNotFoundException('WEG required');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Read);
        try {
            $einheit = $this->wegEinheitRepository->findOneBy([
                'nummer' => $unitNumber,
                'weg' => $weg,
            ]);

            if (!$einheit) {
                throw new \Exception(\sprintf('Unit %s not found', $unitNumber));
            }

            // Validate inputs
            $errors = $this->hgaService->validateCalculationInputs($einheit, $year);
            if (!empty($errors)) {
                throw new \Exception('Validation failed: ' . implode(', ', $errors));
            }

            // Generate Eigentümer report (Zufluss-/Abfluss-Prinzip)
            $reportData = $this->hgaService->generateReportData($einheit, $year, 'eigentuemer');

            return $this->render('hga/pdf_report.html.twig', [
                'data' => $reportData,
                'generatedAt' => new \DateTime(),
                'previewMode' => true,
            ]);
        } catch (\Exception $e) {
            // Return error page
            return $this->render('abrechnung/preview_error.html.twig', [
                'error' => $e->getMessage(),
                'year' => $year,
                'unitNumber' => $unitNumber,
                'wegId' => $weg->getId(),
                'generatedAt' => new \DateTime(),
            ]);
        }
    }

    #[Route('/{year}/preview/{unitNumber}/mieter', name: 'app_abrechnung_preview_mieter', methods: ['GET'])]
    public function previewMieter(Request $request, int $year, string $unitNumber): Response
    {
        $weg = $this->wegRepository->find($request->query->getInt('weg'));
        if (null === $weg) {
            throw $this->createNotFoundException('WEG required');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Read);
        try {
            $einheit = $this->wegEinheitRepository->findOneBy([
                'nummer' => $unitNumber,
                'weg' => $weg,
            ]);

            if (!$einheit) {
                throw new \Exception(\sprintf('Unit %s not found', $unitNumber));
            }

            // Validate inputs
            $errors = $this->hgaService->validateCalculationInputs($einheit, $year);
            if (!empty($errors)) {
                throw new \Exception('Validation failed: ' . implode(', ', $errors));
            }

            // Generate Mieter report (periodengerecht)
            $reportData = $this->hgaService->generateReportData($einheit, $year, 'mieter');

            return $this->render('hga/pdf_report_mieter.html.twig', [
                'data' => $reportData,
                'generatedAt' => new \DateTime(),
                'previewMode' => true,
            ]);
        } catch (\Exception $e) {
            // Return error page
            return $this->render('abrechnung/preview_error.html.twig', [
                'error' => $e->getMessage(),
                'year' => $year,
                'unitNumber' => $unitNumber,
                'wegId' => $weg->getId(),
                'generatedAt' => new \DateTime(),
            ]);
        }
    }

    #[Route('/kontostand/{id}/edit', name: 'app_abrechnung_kontostand_edit', methods: ['GET', 'POST'])]
    public function editKontostand(Request $request, WegKontostand $kontostand): Response
    {
        $this->wegAccess->assertAllowed($kontostand->getWeg(), AccountingPermission::Write);
        if ($request->isMethod('GET')) {
            return $this->redirectToRoute('app_abrechnung_index', [
                'tab' => 'kontostaende',
                'edit_kontostand' => $kontostand->getId(),
            ]);
        }

        $form = $this->createForm(WegKontostandType::class, $kontostand);
        $form->handleRequest($request);

        if ($form->isSubmitted() && !$form->isValid()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('error', $error->getMessage());
            }

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'kontostaende']);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $this->wegAccess->assertAllowed($kontostand->getWeg(), AccountingPermission::Write);
            $existing = $this->wegKontostandRepository->findOneBy([
                'weg' => $kontostand->getWeg(),
                'year' => $kontostand->getYear(),
                'bankkontoTyp' => $kontostand->getBankkontoTyp(),
            ]);

            if ($existing && $existing->getId() !== $kontostand->getId()) {
                $this->addFlash('error', 'Ein Kontostand für WEG, Jahr und Konto-Typ existiert bereits. Bitte bearbeite den vorhandenen Eintrag.');
            } else {
                $this->entityManager->flush();
                $this->addFlash('success', 'Kontostand erfolgreich aktualisiert!');
            }

            return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'kontostaende']);
        }

        return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'kontostaende']);
    }

    #[Route('/kontostand/{id}/delete', name: 'app_abrechnung_kontostand_delete', methods: ['POST'])]
    public function deleteKontostand(Request $request, WegKontostand $kontostand): Response
    {
        $this->wegAccess->assertAllowed($kontostand->getWeg(), AccountingPermission::Write);
        if ($this->isCsrfTokenValid('delete' . $kontostand->getId(), $request->request->get('_token'))) {
            $this->entityManager->remove($kontostand);
            $this->entityManager->flush();

            $this->addFlash('success', 'Kontostand erfolgreich gelöscht!');
        }

        return $this->redirectToRoute('app_abrechnung_index', ['tab' => 'kontostaende']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $input): array
    {
        $input = mb_trim($input);
        if ('' === $input) {
            return [];
        }

        $decoded = json_decode($input, true, 512, \JSON_THROW_ON_ERROR);

        if (!\is_array($decoded)) {
            throw new \InvalidArgumentException('JSON must decode to an object or array.');
        }

        return $decoded;
    }

    /**
     * @param mixed $value
     */
    private function normalizeAmount($value): ?float
    {
        if (null === $value) {
            return null;
        }

        $stringValue = mb_trim((string) $value);
        if ('' === $stringValue) {
            return null;
        }

        $stringValue = str_replace(' ', '', $stringValue);
        if (str_contains($stringValue, ',') && str_contains($stringValue, '.')) {
            $stringValue = str_replace('.', '', $stringValue);
        }
        $stringValue = str_replace(',', '.', $stringValue);

        if ('' === $stringValue || '-' === $stringValue) {
            return null;
        }

        return (float) $stringValue;
    }

    /**
     * @param WegEinheit[] $einheiten
     *
     * @return Dokument[]
     */
    private function generateAbrechnungen(Weg $weg, int $jahr, string $format, array $einheiten): array
    {
        $generatedFiles = [];
        $reportTypes = ['eigentuemer', 'mieter'];

        foreach ($einheiten as $einheit) {
            // Validate once per unit
            $errors = $this->hgaService->validateCalculationInputs($einheit, $jahr);
            if (!empty($errors)) {
                $this->addFlash('error', \sprintf(
                    'Fehler bei der Validierung von Einheit %s: %s',
                    $einheit->getNummer(),
                    implode(', ', $errors)
                ));
                continue;
            }

            foreach ($reportTypes as $reportType) {
                try {
                    $reportContent = $this->pdfReportGenerator->generateReport($einheit, $jahr, [
                        'reportType' => $reportType,
                    ]);

                    $hgaData = $this->hgaService->generateReportData($einheit, $jahr, $reportType);

                    $tempDir = sys_get_temp_dir();
                    $suffix = 'mieter' === $reportType ? '_mieter' : '';
                    $fileName = \sprintf('hausgeldabrechnung_%d_%s_%s%s.pdf',
                        $jahr,
                        $weg->getId(),
                        $einheit->getNummer(),
                        $suffix
                    );
                    $filePath = $tempDir . '/' . $fileName;
                    file_put_contents($filePath, $reportContent);

                    $dokument = $this->saveToDocumentSystem($filePath, $weg, $einheit, $jahr, $format, $hgaData, $reportType);
                    $generatedFiles[] = $dokument;
                } catch (\Exception $e) {
                    error_log(\sprintf('Error generating %s/%s for unit %s: %s', $format, $reportType, $einheit->getNummer(), $e->getMessage()));

                    $this->addFlash('error', \sprintf(
                        'Fehler bei der Generierung von PDF für Einheit %s (%s): %s',
                        $einheit->getNummer(),
                        $reportType,
                        $e->getMessage()
                    ));
                }
            }
        }

        return $generatedFiles;
    }

    /** @param array<array-key, mixed> $hgaData */
    private function saveToDocumentSystem(string $filePath, Weg $weg, WegEinheit $einheit, int $jahr, string $format, array $hgaData, string $reportType = 'eigentuemer'): Dokument
    {
        $fileName = basename($filePath);
        $relativePath = 'hausgeldabrechnung/' . $fileName;

        // Move file to dokument directory
        $projectDir = $this->getParameter('kernel.project_dir');
        $targetDir = (string) $projectDir . '/data/dokumente/hausgeldabrechnung';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $targetPath = $targetDir . '/' . $fileName;
        if (file_exists($filePath)) {
            copy($filePath, $targetPath);
        }

        // Check if document already exists
        $existingDokument = $this->entityManager->getRepository(Dokument::class)
            ->findOneBy(['dateiname' => $fileName]);

        if ($existingDokument) {
            // Update existing document
            $existingDokument->setHgaData($hgaData);
            $existingDokument->setUploadDatum(new \DateTime());
            $dokument = $existingDokument;
        } else {
            // Create new dokument record
            $dokument = new Dokument();
            $dokument->setDateiname($fileName)
                ->setDateipfad($relativePath)
                ->setDateityp($format)
                ->setDategroesse(filesize($targetPath) ?: 0)
                ->setKategorie('hausgeldabrechnung')
                ->setBeschreibung(\sprintf(
                    '%s %d für %s %s',
                    'mieter' === $reportType ? 'Mieterabrechnung' : 'Hausgeldabrechnung',
                    $jahr,
                    $einheit->getNummer(),
                    $einheit->getBezeichnung()
                ))
                ->setWeg($weg)
                ->setAbrechnungsJahr($jahr)
                ->setEinheitNummer($einheit->getNummer())
                ->setFormat($format)
                ->setHgaData($hgaData);

            $this->entityManager->persist($dokument);
        }

        $this->entityManager->flush();

        return $dokument;
    }
}
