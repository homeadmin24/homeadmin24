<?php

declare(strict_types=1);

namespace App\Service;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\KostenkontoVorschlag;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\KategorisierungCorrectionRepository;
use App\Repository\KostenkontoRepository;
use App\Repository\KostenkontoVorschlagRepository;
use App\Repository\ZahlungRepository;
use App\Repository\ZahlungskategorieRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Service for auto-categorizing Zahlung entities based on business rules.
 *
 * This service can be used during CSV import or for bulk categorization.
 */
class ZahlungKategorisierungService
{
    public function __construct(
        private ZahlungskategorieRepository $zahlungskategorieRepository,
        private KostenkontoRepository $kostenkontoRepository,
        private EntityManagerInterface $entityManager,
        private ZahlungRepository $zahlungRepository,
        private KategorisierungCorrectionRepository $correctionRepository,
        private OllamaService $ollamaService,
        private LoggerInterface $logger,
        private KostenkontoVorschlagRepository $vorschlagRepository,
        private bool $aiEnabled = false,
    ) {
    }

    /**
     * Attempt to auto-categorize a payment based on bezeichnung and dienstleister.
     * Returns true if categorization was successful, false otherwise.
     *
     * Only the deterministic rules write a Kostenkonto. The AI fallback stores a
     * suggestion that a person has to confirm, see bestaetigeVorschlag().
     *
     * The WEG is explicit because a payment has no WEG of its own and is not yet
     * assigned during CSV import. Units and AI context stay inside this WEG.
     */
    public function kategorisieren(Zahlung $zahlung, Weg $weg): bool
    {
        if (null === $weg->getId()) {
            throw new \InvalidArgumentException('Persisted WEG required for payment categorization');
        }

        // Skip if already fully categorized (both fields set)
        if (null !== $zahlung->getHauptkategorie() && null !== $zahlung->getKostenkonto()) {
            return false;
        }

        $bezeichnung = mb_strtolower($zahlung->getBezeichnung() ?? '');
        $dienstleister = $zahlung->getDienstleister();
        $dienstleisterName = $dienstleister ? mb_strtolower($dienstleister->getBezeichnung()) : '';
        $dienstleisterArt = $dienstleister ? mb_strtolower($dienstleister->getArtDienstleister() ?? '') : '';

        // Try to find matching kategorie and kostenkonto using pattern matching
        $kategorie = $this->findKategorie($bezeichnung, $dienstleisterName, $dienstleisterArt);
        $kostenkonto = $this->findKostenkonto($bezeichnung, $dienstleisterName, $dienstleisterArt);

        // If pattern matching found a kostenkonto, validate it
        if ($kostenkonto) {
            // Skip if kostenkonto is not active
            if (!$kostenkonto->isActive()) {
                $kostenkonto = null;
            } elseif ($kategorie && !$this->isKostenkontoAllowed($kategorie, $kostenkonto)) {
                $kostenkonto = null;
            }
        }

        // AI fallback: If pattern matching didn't find a kostenkonto and AI is enabled
        if (!$kostenkonto && null === $zahlung->getKostenkonto() && $this->aiEnabled && $this->ollamaService->isEnabled()) {
            $this->suggestKostenkonto($zahlung, $weg, $kategorie ?? $zahlung->getHauptkategorie());
        }

        // Set kategorie if missing
        if ($kategorie && !$zahlung->getHauptkategorie()) {
            $zahlung->setHauptkategorie($kategorie);
        } elseif (!$kategorie && $zahlung->getHauptkategorie()) {
            // Keep existing kategorie if we couldn't find a new one
            $kategorie = $zahlung->getHauptkategorie();
        }

        // Assign kostenkonto if found
        if ($kostenkonto) {
            $zahlung->setKostenkonto($kostenkonto);
        }

        $this->assignBankkontoTyp($zahlung);

        $this->maybeAssignAbrechnungsjahr($zahlung);

        // Auto-assign eigentuemer for Hausgeld payments
        if ($kategorie && Zahlungskategorie::NAME_HAUSGELD_ZAHLUNG === $kategorie->getName() && $dienstleister && !$zahlung->getEigentuemer()) {
            $eigentuemer = $this->findEigentuemer($dienstleister->getBezeichnung(), $weg);
            if ($eigentuemer) {
                $zahlung->setEigentuemer($eigentuemer);
            }
        }

        // Only count as "categorized" if BOTH kategorie and kostenkonto are set
        return null !== $kategorie && null !== $kostenkonto;
    }

    /**
     * Take over the suggested Kostenkonto after a person has confirmed it.
     */
    public function bestaetigeVorschlag(KostenkontoVorschlag $vorschlag, User $user): void
    {
        $zahlung = $vorschlag->getZahlung();
        $kostenkonto = $vorschlag->getKostenkonto();
        if (null !== $zahlung->getKostenkonto()) {
            throw new \DomainException('Die Zahlung hat bereits ein Kostenkonto.');
        }
        if (!$this->isSelectable($kostenkonto, $zahlung->getHauptkategorie())) {
            throw new \DomainException('Das vorgeschlagene Kostenkonto ist inaktiv oder passt nicht zur Kategorie der Zahlung.');
        }

        $vorschlag->confirm($user);
        $zahlung->setKostenkonto($kostenkonto);
        $this->assignBankkontoTyp($zahlung);
    }

    private function suggestKostenkonto(Zahlung $zahlung, Weg $weg, ?Zahlungskategorie $kategorie): void
    {
        if ($this->vorschlagRepository->hasOpen($zahlung)) {
            return;
        }

        $this->logger->info('Pattern matching failed, requesting AI suggestion');
        $aiResult = $this->tryAiCategorization($zahlung, $weg);
        if (null === $aiResult) {
            return;
        }

        $kostenkonto = $this->kostenkontoRepository->findOneBy(['nummer' => $aiResult['kostenkonto']]);
        if (null === $kostenkonto || !$this->isSelectable($kostenkonto, $kategorie)
            || $this->vorschlagRepository->wasRejected($zahlung, $kostenkonto)) {
            return;
        }

        $this->entityManager->persist(new KostenkontoVorschlag($zahlung, $kostenkonto, $aiResult['confidence'], $aiResult['reasoning']));
        $this->logger->info('AI suggestion stored for review', [
            'kostenkonto' => $aiResult['kostenkonto'],
            'confidence' => $aiResult['confidence'],
        ]);
    }

    private function isSelectable(\App\Entity\Kostenkonto $kostenkonto, ?Zahlungskategorie $kategorie): bool
    {
        return $kostenkonto->isActive() && (null === $kategorie || $this->isKostenkontoAllowed($kategorie, $kostenkonto));
    }

    private function findKategorie(string $bezeichnung, string $dienstleisterName, string $dienstleisterArt): ?Zahlungskategorie
    {
        // Expense patterns - Hausmeister (check BEFORE Hausgeld to avoid false matches)
        if (str_contains($bezeichnung, 'hausmeister') || str_contains($dienstleisterArt, 'hausmeister')) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Rechnung von Dienstleister']);
        }

        // Income patterns - Hausgeld/Wohngeld (from keywords OR from property owners)
        if ($this->isHausgeldIncome($bezeichnung) || str_contains($dienstleisterArt, 'eigentümer')) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => Zahlungskategorie::NAME_HAUSGELD_ZAHLUNG]);
        }

        // Income patterns - Interest
        if ($this->isInterestIncome($bezeichnung)) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Zinserträge']);
        }

        // Bank account closure/transfer (check before refunds)
        if ($this->isBankAccountClosure($bezeichnung)) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Sonstige Einnahme']);
        }

        // Income patterns - Corrections/Refunds
        if ($this->isRefund($bezeichnung)) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Gutschrift Dienstleister']);
        }

        // Expense patterns - bank fees
        if ($this->isBankFee($bezeichnung)) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Bankgebühren']);
        }

        // Expense patterns - property management fees
        if ($this->isPropertyManagementFee($bezeichnung, $dienstleisterArt)) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Rechnung von Dienstleister']);
        }

        // Expense patterns - invoices from service providers
        if ($this->isServiceInvoice($bezeichnung, $dienstleisterArt)) {
            return $this->zahlungskategorieRepository->findOneBy(['name' => 'Rechnung von Dienstleister']);
        }

        // Default: no match
        return null;
    }

    private function findKostenkonto(string $bezeichnung, string $dienstleisterName, string $dienstleisterArt): ?\App\Entity\Kostenkonto
    {
        // Bank account closure/transfer
        if ($this->isBankAccountClosure($bezeichnung)) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '049100']); // Kontoübertragung / Kontoauflösung
        }

        // Hausmeister-Sonderleistungen (e.g. Hausmeisterarbeiten 12/2024)
        if (str_contains($bezeichnung, 'hausmeisterarbeiten')
            || str_contains($bezeichnung, 'hausmeister-arbeiten')
            || str_contains($bezeichnung, 'sonderleistung')
            || str_contains($bezeichnung, 'sonderleistungen')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '040101']); // Hausmeister-Sonderleistungen
        }

        // Hausmeister (check BEFORE Hausgeld to avoid false matches with generic WEG keywords)
        if (str_contains($bezeichnung, 'hausmeister') || str_contains($dienstleisterArt, 'hausmeister')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '040100']); // Hausmeisterkosten
        }

        // Hausgeld/Wohngeld income (from keywords OR from property owners)
        if ($this->isHausgeldIncome($bezeichnung) || str_contains($dienstleisterArt, 'eigentümer')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '099900']);
        }

        // Interest income
        if ($this->isInterestIncome($bezeichnung)) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '051000']); // Nebenkosten Geldverkehr
        }

        // Bank fees
        if ($this->isBankFee($bezeichnung)) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '051000']); // Nebenkosten Geldverkehr
        }

        // Property management fees
        if ($this->isPropertyManagementFee($bezeichnung, $dienstleisterArt)) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '050000']); // Verwaltervergütung
        }

        // Heating / Gas / Combined Gas+Water (check BEFORE plain water!)
        if (str_contains($bezeichnung, 'heizung') || str_contains($bezeichnung, 'gas') || str_contains($dienstleisterArt, 'heizung')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '006000']); // Kosten für verbundene Heizungs- und Warmwasserversorgungsanlagen
        }

        // Abwasser/sewage (check before plain water)
        if (str_contains($bezeichnung, 'abwasser')
            || str_contains($dienstleisterName, 'stadtentwasserung')
            || str_contains($dienstleisterName, 'stadtentw')
            || str_contains($dienstleisterArt, 'abwasser')
            || str_contains($bezeichnung, 'kanalgebühr')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '042200']); // Abwasser
        }

        // Water only (after gas and abwasser checks)
        if (str_contains($bezeichnung, 'wasser')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '042000']); // Wasser allgemein
        }

        // Electricity
        if (str_contains($bezeichnung, 'strom') || str_contains($dienstleisterName, 'swm')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '043000']); // Allgemeinstrom
        }

        // Waste management
        if (str_contains($bezeichnung, 'abfall') || str_contains($bezeichnung, 'müll') || str_contains($dienstleisterName, 'awm')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '043200']); // Müllentsorgung
        }

        // Insurance - distinguish between building and liability
        if (str_contains($bezeichnung, 'versicherung') || str_contains($dienstleisterArt, 'versicherung')) {
            // Check for liability insurance keywords
            if (str_contains($bezeichnung, 'haftpflicht') || str_contains($bezeichnung, 'h-38') || str_contains($bezeichnung, 'h -38')) {
                return $this->kostenkontoRepository->findOneBy(['nummer' => '046200']); // Versicherung: Haftpflicht
            }
            // Check for building insurance keywords
            if (str_contains($bezeichnung, 'gebäude') || str_contains($bezeichnung, 'wohngebäude') || str_contains($bezeichnung, 'lw-902')) {
                return $this->kostenkontoRepository->findOneBy(['nummer' => '046000']); // Versicherung: Gebäude
            }

            // Default to building insurance if type is unclear
            return $this->kostenkontoRepository->findOneBy(['nummer' => '046000']); // Versicherung: Gebäude
        }

        // Brandschutz (Fire Protection)
        if (str_contains($bezeichnung, 'brandschutz') || str_contains($dienstleisterArt, 'brandschutz')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '044000']); // Brandschutz
        }

        // Sun protection / Blinds / Windows (Sonnenschutz)
        if (str_contains($bezeichnung, 'sonnenschutz') || str_contains($dienstleisterName, 'sonnenschutz')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '045100']); // Laufende Instandhaltung
        }

        // Measurement devices / Safety equipment testing (Messgeräte)
        if (str_contains($dienstleisterArt, 'messgeräte') || str_contains($dienstleisterArt, 'messgerat')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '045100']); // Laufende Instandhaltung
        }

        // Sanitary work (Sanitär)
        if (str_contains($dienstleisterArt, 'sanitär') || str_contains($dienstleisterArt, 'sanitar')) {
            return $this->kostenkontoRepository->findOneBy(['nummer' => '045100']); // Laufende Instandhaltung
        }

        // Heating is already handled by the earlier 006000 branch. Do not
        // silently introduce a different maintenance allocation in this cleanup.

        return null;
    }

    private function assignBankkontoTyp(Zahlung $zahlung): void
    {
        // Default to Hausgeld unless the kostenkonto indicates Ruecklage
        $kostenkonto = $zahlung->getKostenkonto();
        if ($kostenkonto && \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG === $kostenkonto->getKategorisierungsTyp()) {
            $zahlung->setBankkontoTyp('ruecklage');
        } else {
            $zahlung->setBankkontoTyp('hausgeld');
        }
    }

    private function isHausgeldIncome(string $bezeichnung): bool
    {
        $keywords = ['wohngeld', 'hausgeld', 'nachzahlung'];

        foreach ($keywords as $keyword) {
            if (str_contains($bezeichnung, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function isPropertyManagementFee(string $bezeichnung, string $dienstleisterArt): bool
    {
        // Check for Hausverwaltung in bezeichnung or art
        if (str_contains($bezeichnung, 'hausverwaltung') || str_contains($dienstleisterArt, 'hausverwaltung')) {
            return true;
        }

        return false;
    }

    private function isInterestIncome(string $bezeichnung): bool
    {
        return str_contains($bezeichnung, 'habenzins');
    }

    private function isBankAccountClosure(string $bezeichnung): bool
    {
        // Detect bank account closures/transfers (not actual income)
        return str_contains($bezeichnung, 'kontoauflösung')
               || (str_contains($bezeichnung, 'ausgleich des kontosaldos') && str_contains($bezeichnung, 'konto'));
    }

    private function isRefund(string $bezeichnung): bool
    {
        $keywords = ['gutschr', 'rückerstattung'];

        foreach ($keywords as $keyword) {
            if (str_contains($bezeichnung, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function isBankFee(string $bezeichnung): bool
    {
        $feeKeywords = ['pauschalen', 'entgelte', 'porto', 'kapitalertragsteuer', 'solidaritaetszuschlag'];

        foreach ($feeKeywords as $keyword) {
            if (str_contains($bezeichnung, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function isServiceInvoice(string $bezeichnung, string $dienstleisterArt): bool
    {
        // Check for invoice patterns
        $invoicePatterns = [
            'rg nr', 'rechnung', 're-', 'rn.', 'inv-', 'abschlag',
            'vertragskontonummer', 'datum', 'betrag', 'eur', 'zb ', 'faellig',
        ];

        foreach ($invoicePatterns as $pattern) {
            if (str_contains($bezeichnung, $pattern)) {
                return true;
            }
        }

        // Check for service types that usually send invoices
        $serviceTypes = ['hausmeister', 'heizung', 'sanitär', 'energie', 'müll', 'versicherung', 'abwasser'];

        foreach ($serviceTypes as $type) {
            if (str_contains($dienstleisterArt, $type)) {
                return true;
            }
        }

        return false;
    }

    private function maybeAssignAbrechnungsjahr(Zahlung $zahlung): void
    {
        if (null !== $zahlung->getAbrechnungsjahrZuordnung()) {
            return;
        }

        $buchungsjahr = (int) $zahlung->getDatum()->format('Y');
        $bezeichnung = mb_strtolower($zahlung->getBezeichnung() ?? '');
        $year = $this->extractServiceYear($bezeichnung);

        // Use extracted year if it differs from booking year, otherwise fall back to booking year
        $zahlung->setAbrechnungsjahrZuordnung(null !== $year && $year !== $buchungsjahr ? $year : $buchungsjahr);
    }

    private function extractServiceYear(string $bezeichnung): ?int
    {
        if (!preg_match('/\\b(0?[1-9]|1[0-2])\\/(20\\d{2})\\b/', $bezeichnung, $matches)) {
            return null;
        }

        return (int) $matches[2];
    }

    private function isKostenkontoAllowed(Zahlungskategorie $kategorie, \App\Entity\Kostenkonto $kostenkonto): bool
    {
        $fieldConfig = $kategorie->getFieldConfig();
        $allowedKostenkontos = $fieldConfig['kostenkonto_filter'] ?? [];

        // If no filter is set, all kostenkonto are allowed
        if (empty($allowedKostenkontos)) {
            return true;
        }

        // Check if the kostenkonto number (not ID!) is in the allowed list
        // The filter can contain either IDs or numbers (strings like "049000")
        return \in_array($kostenkonto->getId(), $allowedKostenkontos, true)
            || \in_array($kostenkonto->getNummer(), $allowedKostenkontos, true);
    }

    /**
     * Find WegEinheit (property owner) of the given WEG by dienstleister name.
     * Matches dienstleister name against miteigentuemer field using fuzzy matching.
     */
    private function findEigentuemer(string $dienstleisterName, Weg $weg): ?\App\Entity\WegEinheit
    {
        $wegEinheitRepository = $this->entityManager->getRepository(\App\Entity\WegEinheit::class);
        $allEinheiten = $wegEinheitRepository->findBy(['weg' => $weg]);

        $normalizedDienstleister = $this->normalizeString($dienstleisterName);

        $bestMatch = null;
        $bestScore = 0.0;

        foreach ($allEinheiten as $einheit) {
            $normalizedEigentuemer = $this->normalizeString($einheit->getMiteigentuemer());

            // Calculate similarity score
            $score = $this->calculateNameSimilarity($normalizedDienstleister, $normalizedEigentuemer);

            if ($score > $bestScore && $score >= 0.6) {
                $bestScore = $score;
                $bestMatch = $einheit;
            }
        }

        return $bestMatch;
    }

    /**
     * Normalize string for comparison (lowercase, remove special chars).
     */
    private function normalizeString(string $str): string
    {
        $str = mb_strtolower($str, 'UTF-8');

        // Replace German umlauts
        $replacements = [
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        ];
        $str = str_replace(array_keys($replacements), array_values($replacements), $str);

        // Remove special characters except spaces
        $str = preg_replace('/[^a-z0-9\s]/', '', $str);

        // Normalize whitespace
        $str = preg_replace('/\s+/', ' ', $str);

        return mb_trim($str);
    }

    /**
     * Calculate similarity between two names.
     * Uses minimum word count to avoid penalizing shorter names.
     */
    private function calculateNameSimilarity(string $name1, string $name2): float
    {
        // Split into words
        $words1 = explode(' ', $name1);
        $words2 = explode(' ', $name2);

        $matchCount = 0;

        // Check how many words from name1 appear in name2
        foreach ($words1 as $word1) {
            if (mb_strlen($word1) < 3) {
                continue;
            } // Skip short words

            foreach ($words2 as $word2) {
                if (mb_strlen($word2) < 3) {
                    continue;
                }

                // Exact match or substring match
                if ($word1 === $word2 || str_contains($word2, $word1) || str_contains($word1, $word2)) {
                    ++$matchCount;
                    break;
                }
            }
        }

        // Calculate score based on MINIMUM word count to handle single vs. multiple owner names
        $minWords = min(\count($words1), \count($words2));

        // explode() always yields at least one element, even for an empty name.
        return $matchCount / $minWords;
    }

    /**
     * Get historical payments similar to the current payment for AI context.
     *
     * @return list<array{date: string|null, purpose: string|null, partner: string|null, amount: string|null, kategorie: string}>
     */
    private function getHistoricalPayments(Zahlung $zahlung, Weg $weg): array
    {
        $partner = $zahlung->getBuchungspartner();
        if (!$partner) {
            return [];
        }

        // Find similar payments from the last 12 months
        $qb = $this->zahlungRepository->createQueryBuilder('z');
        $qb->join('z.dienstleister', 'd')
            ->where('d.bezeichnung LIKE :partner')
            ->andWhere('z.kostenkonto IS NOT NULL')
            ->andWhere('z.datum >= :since')
            ->andWhere('z.id != :currentId')
            ->andWhere('z.id IN (SELECT tenant.sourceId FROM ' . LegacyWegAssignment::class . ' tenant WHERE tenant.sourceType = :tenantSource AND tenant.weg = :tenantWeg)')
            ->setParameter('partner', '%' . $partner . '%')
            ->setParameter('since', new \DateTime('-12 months'))
            ->setParameter('currentId', $zahlung->getId() ?? 0)
            ->setParameter('tenantSource', LegacyWegSource::Zahlung)
            ->setParameter('tenantWeg', $weg)
            ->orderBy('z.datum', 'DESC')
            ->setMaxResults(5);

        $results = $qb->getQuery()->getResult();

        $historicalData = [];
        foreach ($results as $payment) {
            $historicalData[] = [
                'date' => $payment->getDatum()?->format('Y-m-d'),
                'purpose' => $payment->getBezeichnung(),
                'partner' => $payment->getBuchungspartner(),
                'amount' => $payment->getBetrag(),
                'kategorie' => $payment->getKostenkonto()?->getNummer() . ' - ' . $payment->getKostenkonto()?->getBezeichnung(),
            ];
        }

        return $historicalData;
    }

    /**
     * Get learning examples from user corrections for AI context.
     *
     * @return list<array{bezeichnung: string, partner: string|null, betrag: string, kostenkonto: string|null, bezeichnung_konto: string|null, was_corrected_from: string|null}>
     */
    private function getLearningExamples(Zahlung $zahlung, Weg $weg): array
    {
        $partner = $zahlung->getBuchungspartner();
        if (!$partner) {
            return [];
        }

        // Find corrections for similar payments
        $corrections = $this->correctionRepository->findByPartnerPattern($weg, $partner, 5);

        $learningExamples = [];
        foreach ($corrections as $correction) {
            $learningExamples[] = [
                'bezeichnung' => $correction->getZahlungBezeichnung(),
                'partner' => $correction->getZahlungPartner(),
                'betrag' => $correction->getZahlungBetrag(),
                'kostenkonto' => $correction->getActualKostenkonto()->getNummer(),
                'bezeichnung_konto' => $correction->getActualKostenkonto()->getBezeichnung(),
                'was_corrected_from' => $correction->getSuggestedKostenkonto()?->getNummer(),
            ];
        }

        return $learningExamples;
    }

    /**
     * Try to categorize payment using AI.
     *
     * @return array{kostenkonto: string, confidence: float, reasoning: string}|null
     */
    private function tryAiCategorization(Zahlung $zahlung, Weg $weg): ?array
    {
        $amount = $zahlung->getBetrag();
        if (null === $amount || !is_numeric($amount) || !is_finite((float) $amount)) {
            return null; // Missing/invalid amounts must not become an invented zero.
        }

        try {
            // Get all active kostenkonto for AI to choose from
            $allKostenkonto = $this->kostenkontoRepository->findBy(['isActive' => true]);
            $availableKategorien = [];

            foreach ($allKostenkonto as $konto) {
                $availableKategorien[] = [
                    'nummer' => $konto->getNummer(),
                    'bezeichnung' => $konto->getBezeichnung(),
                ];
            }

            // Get historical context and learning examples
            $historicalData = $this->getHistoricalPayments($zahlung, $weg);
            $learningExamples = $this->getLearningExamples($zahlung, $weg);

            // Call AI service
            $result = $this->ollamaService->suggestKostenkonto(
                bezeichnung: $zahlung->getBezeichnung() ?? '',
                partner: $zahlung->getBuchungspartner() ?? '',
                betrag: (float) $amount, // Legacy AI context only; never an authoritative calculation.
                historicalData: $historicalData,
                learningExamples: $learningExamples,
                availableKategorien: $availableKategorien,
            );

            return $this->validateAiCategorization($result);
        } catch (\Exception $e) {
            $this->logger->error('AI categorization failed', [
                'exception_class' => $e::class,
                'zahlung_id' => $zahlung->getId(),
            ]);

            return null;
        }
    }

    /**
     * Validate the legacy categorization field schema before domain use.
     * Extra provider keys are not copied; this is not an accounting calculation.
     *
     * @param array<array-key, mixed> $result
     *
     * @return array{kostenkonto: string, confidence: float, reasoning: string}|null
     */
    private function validateAiCategorization(array $result): ?array
    {
        $account = $result['kostenkonto'] ?? null;
        $confidence = $result['confidence'] ?? null;
        $reasoning = $result['reasoning'] ?? null;
        if (!\is_string($account) || '' === mb_trim($account)
            || (!\is_float($confidence) && !\is_int($confidence))
            || !is_finite((float) $confidence) || $confidence < 0 || $confidence > 1
            || !\is_string($reasoning)) {
            return null;
        }

        return ['kostenkonto' => $account, 'confidence' => (float) $confidence, 'reasoning' => $reasoning];
    }
}
