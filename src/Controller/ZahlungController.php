<?php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\WegEinheit;
use App\Repository\DienstleisterRepository;
use App\Repository\KostenkontoRepository;
use App\Repository\KostenkontoVorschlagRepository;
use App\Repository\WegRepository;
use App\Repository\ZahlungRepository;
use App\Repository\ZahlungskategorieRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use App\Service\ZahlungKategorisierungService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/zahlung')]
class ZahlungController extends AbstractController
{
    #[Route('/', name: 'app_zahlung_index', methods: ['GET'])]
    public function index(Request $request, ZahlungRepository $zahlungRepository, KostenkontoRepository $kostenkontoRepository, ZahlungskategorieRepository $zahlungskategorieRepository, DienstleisterRepository $dienstleisterRepository, EntityManagerInterface $entityManager, LegacyWegAccess $wegAccess, WegMembershipAccess $membershipAccess, WegRepository $wegRepository, KostenkontoVorschlagRepository $vorschlagRepository): Response
    {
        $allowedIds = $wegAccess->readableSourceIds(LegacyWegSource::Zahlung);
        // Get filter parameters
        $kostenkontoId = $request->query->get('kostenkonto');
        $zahlungskategorieId = $request->query->get('zahlungskategorie');
        $dienstleisterId = $request->query->get('dienstleister');
        $wegEinheitId = $request->query->get('weg_einheit');
        $abrechnungsjahr = $request->query->get('abrechnungsjahr');
        $onlyUncategorized = $request->query->getBoolean('only_uncategorized');
        $showSimulations = $request->query->getBoolean('show_simulations', true);
        $transactionType = $request->query->get('transaction_type'); // 'all', 'income', 'expense'

        // Get date range parameters
        $startDateString = $request->query->get('start_datum');
        $endDateString = $request->query->get('end_datum');

        $startDate = null;
        $endDate = null;

        if ($startDateString) {
            try {
                $startDate = new \DateTime($startDateString);
                $startDate->setTime(0, 0, 0);
            } catch (\Exception $e) {
                $this->addFlash('error', 'Ungültiges Startdatum');
            }
        }

        if ($endDateString) {
            try {
                $endDate = new \DateTime($endDateString);
                $endDate->setTime(23, 59, 59);
            } catch (\Exception $e) {
                $this->addFlash('error', 'Ungültiges Enddatum');
            }
        }

        // Build criteria for filtering
        if ($onlyUncategorized) {
            // Find payments where hauptkategorie OR kostenkonto is missing
            $zahlungen = $zahlungRepository->findUncategorizedForIds($allowedIds);
        } elseif ($startDate || $endDate) {
            // Use new flexible filtering method when date range is provided
            $criteria = [];
            if ($kostenkontoId) {
                $criteria['kostenkonto'] = $kostenkontoId;
            }
            if ($zahlungskategorieId) {
                $criteria['hauptkategorie'] = $zahlungskategorieId;
            }
            if ($dienstleisterId) {
                $criteria['dienstleister'] = $dienstleisterId;
            }
            if ($wegEinheitId) {
                $criteria['eigentuemer'] = $wegEinheitId;
            }
            if ($abrechnungsjahr) {
                $criteria['abrechnungsjahrZuordnung'] = $abrechnungsjahr;
            }

            $zahlungen = $zahlungRepository->findByFilters($criteria, $allowedIds, $startDate, $endDate);
        } else {
            $criteria = [];
            if ($kostenkontoId) {
                $criteria['kostenkonto'] = $kostenkontoId;
            }
            if ($zahlungskategorieId) {
                $criteria['hauptkategorie'] = $zahlungskategorieId;
            }
            if ($dienstleisterId) {
                $criteria['dienstleister'] = $dienstleisterId;
            }
            if ($wegEinheitId) {
                $criteria['eigentuemer'] = $wegEinheitId;
            }
            if ($abrechnungsjahr) {
                $criteria['abrechnungsjahrZuordnung'] = $abrechnungsjahr;
            }

            // Get filtered payments
            $criteria['id'] = $allowedIds;
            $zahlungen = [] === $allowedIds ? [] : $zahlungRepository->findBy($criteria, ['datum' => 'DESC']);
        }

        // Apply transaction type filter (income/expense) after fetching
        if ('income' === $transactionType) {
            $zahlungen = array_values(array_filter($zahlungen, static fn ($z) => $z->getBetrag() > 0));
        } elseif ('expense' === $transactionType) {
            $zahlungen = array_values(array_filter($zahlungen, static fn ($z) => $z->getBetrag() < 0));
        }
        if (!$showSimulations) {
            $zahlungen = array_values(array_filter($zahlungen, static fn ($z) => !$z->isSimulation()));
        }

        // Calculate saldo (sum of all filtered payments)
        $saldo = 0;
        $incomeSum = 0.0;
        $expenseSum = 0.0;
        $incomeCount = 0;
        $expenseCount = 0;
        foreach ($zahlungen as $zahlung) {
            $betrag = $zahlung->getBetrag();
            $saldo += $betrag;
            if ($betrag > 0) {
                $incomeSum += $betrag;
                ++$incomeCount;
            } elseif ($betrag < 0) {
                $expenseSum += $betrag;
                ++$expenseCount;
            }
        }

        // Check if any filter is active
        $hasActiveFilter = $kostenkontoId || $zahlungskategorieId || $dienstleisterId || $wegEinheitId || $abrechnungsjahr || $onlyUncategorized || !$showSimulations || $startDateString || $endDateString || $transactionType;

        // Get all data for filter dropdowns
        $kostenkontos = $kostenkontoRepository->findBy(['isActive' => true], ['nummer' => 'ASC']);
        $zahlungskategorien = $zahlungskategorieRepository->findBy([], ['name' => 'ASC']);
        $dienstleister = $dienstleisterRepository->findServiceProvidersOnly();
        $wegIds = $membershipAccess->readableWegIds();
        $wegs = [] === $wegIds ? [] : $wegRepository->findBy(['id' => $wegIds]);
        $wegEinheiten = [] === $wegs ? [] : $entityManager->getRepository(WegEinheit::class)->findBy(['weg' => $wegs], ['nummer' => 'ASC']);

        return $this->render('zahlung/index.html.twig', [
            'zahlungen' => $zahlungen,
            'kostenkontos' => $kostenkontos,
            'zahlungskategorien' => $zahlungskategorien,
            'dienstleister' => $dienstleister,
            'wegEinheiten' => $wegEinheiten,
            'selectedKostenkonto' => $kostenkontoId,
            'selectedZahlungskategorie' => $zahlungskategorieId,
            'selectedDienstleister' => $dienstleisterId,
            'selectedWegEinheit' => $wegEinheitId,
            'selectedAbrechnungsjahr' => $abrechnungsjahr,
            'onlyUncategorized' => $onlyUncategorized,
            'showSimulations' => $showSimulations,
            'startDatum' => $startDateString,
            'endDatum' => $endDateString,
            'transactionType' => $transactionType,
            'saldo' => $saldo,
            'incomeSum' => $incomeSum,
            'expenseSum' => $expenseSum,
            'incomeCount' => $incomeCount,
            'expenseCount' => $expenseCount,
            'hasActiveFilter' => $hasActiveFilter,
            'kontoVorschlaege' => $vorschlagRepository->openByZahlungId($zahlungen),
            'writableZahlungIds' => $wegAccess->writableSourceIds(LegacyWegSource::Zahlung),
            'canCategorize' => [] !== $membershipAccess->writableWegIds(),
        ]);
    }

    #[Route('/bulk-kategorisieren', name: 'app_zahlung_bulk_kategorisieren', methods: ['POST'])]
    public function bulkKategorisieren(
        Request $request,
        ZahlungRepository $zahlungRepository,
        ZahlungKategorisierungService $kategorisierungService,
        EntityManagerInterface $entityManager,
        LegacyWegAccess $wegAccess,
        WegMembershipAccess $membershipAccess,
        KostenkontoVorschlagRepository $vorschlagRepository,
    ): Response {
        if (!$this->isCsrfTokenValid('bulk_kategorisieren', $request->request->get('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');

            return $this->redirectToRoute('app_zahlung_index');
        }

        if ([] === $membershipAccess->writableWegIds()) {
            throw $this->createAccessDeniedException('WEG write access required for bulk categorization');
        }

        // Get all writable uncategorized payments (missing hauptkategorie OR kostenkonto)
        $zahlungen = $zahlungRepository->findUncategorizedForIds($wegAccess->writableSourceIds(LegacyWegSource::Zahlung));

        $categorized = 0;
        foreach ($zahlungen as $zahlung) {
            $weg = $wegAccess->assertAllowed(LegacyWegSource::Zahlung, $zahlung->getId(), AccountingPermission::Write);
            if ($kategorisierungService->kategorisieren($zahlung, $weg)) {
                ++$categorized;
            }
        }

        $entityManager->flush();

        $suggested = \count($vorschlagRepository->openByZahlungId($zahlungen));
        $uncategorized = \count($zahlungen) - $categorized - $suggested;

        if ($categorized > 0) {
            $this->addFlash('success', \sprintf(
                '%d Zahlungen wurden automatisch kategorisiert.',
                $categorized
            ));
        }

        if ($suggested > 0) {
            $this->addFlash('info', \sprintf(
                'Für %d Zahlungen liegt ein KI-Vorschlag vor. Das Kostenkonto wird erst nach Ihrer Bestätigung übernommen.',
                $suggested
            ));
        }

        if ($uncategorized > 0) {
            $this->addFlash('warning', \sprintf(
                '%d Zahlungen konnten nicht automatisch kategorisiert werden und benötigen manuelle Kategorisierung.',
                $uncategorized
            ));
        }

        if (0 === \count($zahlungen)) {
            $this->addFlash('info', 'Alle Zahlungen sind bereits kategorisiert.');
        }

        return $this->redirectToRoute('app_zahlung_index');
    }
}
