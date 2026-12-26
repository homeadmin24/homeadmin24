<?php

declare(strict_types=1);

namespace App\Service;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Entity\LegacyWegAssignment;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\DienstleisterRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\ZahlungRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Legacy CSV contract; float amounts here are not canonical accounting values.
 *
 * @phpstan-type LegacyTransaction array{account: string, booking_date: \DateTime, value_date: \DateTime, booking_text: string, purpose: string, creditor_id: string, mandate_reference: string, end_to_end_reference: string, collector_reference: string, original_amount: string, charge_back_fee: string, partner: string, iban: string, bic: string, amount: float, currency: string, info: string}
 * @phpstan-type PreviewTransaction array{date: string, type: string, typeClass: string, partner: string, purpose: string, amount: string, amountClass: string, status: string, statusClass: string, isDuplicate: bool}
 */
class BankStatementParsingService
{
    /** @var array<int, list<int>> */
    private array $paymentIdsByWeg = [];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DienstleisterRepository $dienstleisterRepository,
        private ZahlungRepository $zahlungRepository,
        private ZahlungKategorisierungService $kategorisierungService,
        private string $projectDir,
        private LegacyWegAssignmentRepository $assignments,
    ) {
    }

    /**
     * @return array{totalCount: int, dateFrom: string, dateTo: string, incomeCount: int, incomeAmount: string, expenseCount: int, expenseAmount: string, newProvidersCount: int, newProviders: list<string>, duplicateCount: int, previewTransactions: list<PreviewTransaction>, allTransactions: non-empty-list<LegacyTransaction>}
     */
    public function parseCSVPreview(Dokument $dokument): array
    {
        $filePath = DocumentStoragePath::existingFile($this->projectDir, $dokument->getDateipfad());

        if (null === $filePath) {
            throw new \Exception('CSV-Datei nicht gefunden');
        }
        $weg = $dokument->getWeg();
        if (null === $weg || null === $weg->getId()) {
            throw new \InvalidArgumentException('Explicit persisted WEG required for CSV preview');
        }

        $transactions = $this->parseCSVFile($filePath);
        if ([] === $transactions) {
            throw new \InvalidArgumentException('CSV-Datei enthält keine verarbeitbaren Buchungen');
        }
        foreach ($transactions as $transaction) {
            $date = clone $transaction['booking_date'];
            $date->setTime(0, 0, 0);
            $amount = number_format($transaction['amount'], 2, '.', '');
            if (null !== $this->zahlungRepository->findUnassignedByDateAndAmount($date, $amount)) {
                throw new \DomainException('Matching legacy payment needs an explicit WEG assignment before import');
            }
        }

        $newProviders = $this->getNewProviders($transactions);

        return [
            'totalCount' => \count($transactions),
            'dateFrom' => $this->getMinDate($transactions),
            'dateTo' => $this->getMaxDate($transactions),
            'incomeCount' => $this->countByType($transactions, 'income'),
            'incomeAmount' => $this->formatAmount($this->sumByType($transactions, 'income')),
            'expenseCount' => $this->countByType($transactions, 'expense'),
            'expenseAmount' => $this->formatAmount($this->sumByType($transactions, 'expense')),
            'newProvidersCount' => \count($newProviders),
            'newProviders' => $newProviders,
            'duplicateCount' => $this->countDuplicates($transactions, $weg),
            'previewTransactions' => $this->formatPreviewTransactions($transactions, $weg),
            'allTransactions' => $transactions,
        ];
    }

    /**
     * @param array{import_mode?: string, create_providers?: bool} $options
     *
     * @return array{imported: int, skipped: int, newProviders: int, categorized: int, uncategorized: int}
     */
    public function importTransactions(Dokument $dokument, array $options = []): array
    {
        $weg = $dokument->getWeg();
        if (null === $weg || null === $weg->getId()) {
            throw new \InvalidArgumentException('Explicit persisted WEG required for CSV import');
        }
        $importAll = 'all' === ($options['import_mode'] ?? 'new');
        $createProviders = $options['create_providers'] ?? true;

        error_log('Import starting - mode: ' . ($importAll ? 'all' : 'new-only') . ', create providers: ' . ($createProviders ? 'yes' : 'no'));

        $previewData = $this->parseCSVPreview($dokument);
        $transactions = $previewData['allTransactions'];

        // Reverse order to import latest entries first (so they get higher IDs)
        $transactions = array_reverse($transactions);

        error_log('Found ' . \count($transactions) . ' transactions to process');

        $imported = 0;
        $skipped = 0;
        $newProviders = 0;
        $categorized = 0;
        $createdPayments = [];

        foreach ($transactions as $transaction) {
            error_log('Processing transaction');

            // Skip duplicates if not importing all
            if (!$importAll && $this->isDuplicate($transaction, $weg)) {
                error_log('Skipping duplicate transaction');
                ++$skipped;
                continue;
            }

            // Create or find Dienstleister
            $dienstleister = $this->findOrCreateDienstleister($transaction['partner'], $createProviders);

            // If no partner (bank fees), assign to KSK bank
            if (!$dienstleister && empty($transaction['partner'])) {
                $dienstleister = $this->findOrCreateDienstleister('Kreissparkasse MSE', true);
                error_log('Assigned bank fee to KSK bank');
            }

            if (!$dienstleister && $createProviders) {
                ++$newProviders;
                error_log('Created new provider');
            }

            // Create Zahlung
            try {
                $zahlung = $this->createZahlung($transaction, $dienstleister);

                // Auto-categorize
                if ($this->kategorisierungService->kategorisieren($zahlung, $weg)) {
                    ++$categorized;
                    error_log('Auto-categorized payment');
                }

                error_log('Created payment ID: ' . ($zahlung->getId() ?: 'pending'));
                $createdPayments[] = $zahlung;
                ++$imported;
            } catch (\Exception $e) {
                error_log('Failed to create payment: ' . $e::class);
                throw $e;
            }
        }

        error_log("Before flush - imported: $imported, skipped: $skipped, newProviders: $newProviders");

        try {
            $this->entityManager->flush();
            error_log('After flush completed successfully');
            foreach ($createdPayments as $zahlung) {
                $zahlungId = $zahlung->getId();
                if (null === $zahlungId) {
                    throw new \LogicException('Payment ID missing after CSV import flush');
                }
                $this->entityManager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $zahlungId, $weg));
            }
            if ([] !== $createdPayments) {
                $this->entityManager->flush();
            }
        } catch (\Exception $e) {
            error_log('Flush failed: ' . $e::class);
            throw $e;
        }

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'newProviders' => $newProviders,
            'categorized' => $categorized,
            'uncategorized' => $imported - $categorized,
        ];
    }

    /** @return list<LegacyTransaction> */
    private function parseCSVFile(string $filePath): array
    {
        $transactions = [];

        // Read file content and detect/convert encoding
        $content = file_get_contents($filePath);
        if (false === $content) {
            throw new \Exception('Fehler beim Lesen der CSV-Datei');
        }

        // Detect encoding and convert to UTF-8 (avoid double-encoding valid UTF-8 files)
        if (!mb_check_encoding($content, 'UTF-8')) {
            $encoding = mb_detect_encoding($content, ['UTF-8', 'ISO-8859-1', 'Windows-1252', 'CP1252'], true);
            if (false === $encoding) {
                $encoding = 'ISO-8859-1';
            }
            $content = mb_convert_encoding($content, 'UTF-8', $encoding);
        }

        // Create temporary file with UTF-8 content
        $tempFile = tmpfile();
        if (!$tempFile) {
            throw new \Exception('Fehler beim Erstellen der temporären Datei');
        }

        fwrite($tempFile, $content);
        rewind($tempFile);

        // Skip header row
        $header = fgetcsv($tempFile, 0, ';', '"', '\\');

        while (($row = fgetcsv($tempFile, 0, ';', '"', '\\')) !== false) {
            if (\count($row) < 17) {
                continue; // Skip incomplete rows
            }

            $transactions[] = [
                'account' => mb_trim($row[0], '"'),
                'booking_date' => $this->parseDate(mb_trim($row[1], '"')),
                'value_date' => $this->parseDate(mb_trim($row[2], '"')),
                'booking_text' => mb_trim($row[3], '"'),
                'purpose' => mb_trim($row[4], '"'),
                'creditor_id' => mb_trim($row[5], '"'),
                'mandate_reference' => mb_trim($row[6], '"'),
                'end_to_end_reference' => mb_trim($row[7], '"'),
                'collector_reference' => mb_trim($row[8], '"'),
                'original_amount' => mb_trim($row[9], '"'),
                'charge_back_fee' => mb_trim($row[10], '"'),
                'partner' => mb_trim($row[11], '"'),
                'iban' => mb_trim($row[12], '"'),
                'bic' => mb_trim($row[13], '"'),
                'amount' => $this->parseAmount(mb_trim($row[14], '"')),
                'currency' => mb_trim($row[15], '"'),
                'info' => mb_trim($row[16], '"'),
            ];
        }

        fclose($tempFile);

        return $transactions;
    }

    private function parseDate(string $dateString): \DateTime
    {
        // Handle DD.MM.YY format
        $date = \DateTime::createFromFormat('d.m.y', $dateString);
        if (!$date) {
            $date = \DateTime::createFromFormat('d.m.Y', $dateString);
        }

        if (!$date) {
            throw new \Exception("Ungültiges Datumsformat: {$dateString}");
        }

        return $date;
    }

    private function parseAmount(string $amountString): float
    {
        // Handle German number format (1.234,56 or -1.234,56)
        $cleanAmount = str_replace(['.', ','], ['', '.'], $amountString);

        return (float) $cleanAmount;
    }

    /** @param non-empty-list<LegacyTransaction> $transactions */
    private function getMinDate(array $transactions): string
    {
        $dates = array_column($transactions, 'booking_date');
        usort($dates, static fn ($a, $b) => $a <=> $b);

        return reset($dates)->format('d.m.Y');
    }

    /** @param non-empty-list<LegacyTransaction> $transactions */
    private function getMaxDate(array $transactions): string
    {
        $dates = array_column($transactions, 'booking_date');
        usort($dates, static fn ($a, $b) => $b <=> $a);

        return reset($dates)->format('d.m.Y');
    }

    /** @param list<LegacyTransaction> $transactions */
    private function countByType(array $transactions, string $type): int
    {
        return \count(array_filter($transactions, static fn ($t) => ('income' === $type && $t['amount'] > 0)
            || ('expense' === $type && $t['amount'] < 0)
        ));
    }

    /** @param list<LegacyTransaction> $transactions */
    private function sumByType(array $transactions, string $type): float
    {
        return array_sum(array_map(
            static fn ($t) => ('income' === $type && $t['amount'] > 0)
                     || ('expense' === $type && $t['amount'] < 0) ? $t['amount'] : 0,
            $transactions
        ));
    }

    /**
     * @param list<LegacyTransaction> $transactions
     *
     * @return list<string>
     */
    private function getNewProviders(array $transactions): array
    {
        $partners = array_unique(array_column($transactions, 'partner'));
        $newProviders = [];

        foreach ($partners as $partner) {
            if (empty($partner)) {
                continue;
            }

            // Check known alias mappings first
            $mappedName = $this->mapKnownAlias($partner);
            if ($mappedName !== $partner) {
                $existing = $this->dienstleisterRepository->findOneBy(['bezeichnung' => $mappedName]);
                if ($existing) {
                    continue; // Found via alias mapping
                }
            }

            // Try exact match first
            $existing = $this->dienstleisterRepository->findOneBy(['bezeichnung' => $partner]);

            // If no exact match, try fuzzy matching
            if (!$existing) {
                $existing = $this->findSimilarDienstleister($partner);
            }

            // If still not found, it's a new provider
            if (!$existing) {
                $newProviders[] = $partner;
            }
        }

        return $newProviders;
    }

    /** @param list<LegacyTransaction> $transactions */
    private function countDuplicates(array $transactions, Weg $weg): int
    {
        $duplicates = 0;

        foreach ($transactions as $transaction) {
            if ($this->isDuplicate($transaction, $weg)) {
                ++$duplicates;
            }
        }

        return $duplicates;
    }

    /** @param LegacyTransaction $transaction */
    private function isDuplicate(array $transaction, Weg $weg): bool
    {
        $allowedIds = $this->assignedPaymentIds($weg);
        if ([] === $allowedIds) {
            return false;
        }
        // Format amount the same way as when creating payment (string with 2 decimals)
        $formattedAmount = number_format($transaction['amount'], 2, '.', '');

        // Normalize date to midnight for comparison (date column has no time component)
        $date = clone $transaction['booking_date'];
        $date->setTime(0, 0, 0);

        // Try exact match first (date + amount + purpose)
        $existing = $this->zahlungRepository->findOneBy([
            'id' => $allowedIds,
            'datum' => $date,
            'betrag' => $formattedAmount,
            'bezeichnung' => $transaction['purpose'],
        ]);

        if ($existing) {
            return true;
        }

        // For generic booking texts (GUTSCHR, LASTSCHRIFT, etc.), also check by date + amount + partner
        // This catches duplicates where purpose field varies but the transaction is the same
        if (!empty($transaction['partner'])) {
            // Check for dienstleister match (expenses)
            $dienstleister = $this->dienstleisterRepository->findOneBy(['bezeichnung' => $transaction['partner']]);
            if (!$dienstleister) {
                $dienstleister = $this->findSimilarDienstleister($transaction['partner']);
            }

            if ($dienstleister) {
                $qb = $this->zahlungRepository->createQueryBuilder('z');
                $existing = $qb
                    ->where('z.datum = :datum')
                    ->andWhere('z.betrag = :betrag')
                    ->andWhere('z.dienstleister = :dienstleister')
                    ->andWhere('z.id IN (:allowedIds)')
                    ->setParameter('datum', $date)
                    ->setParameter('betrag', $formattedAmount)
                    ->setParameter('dienstleister', $dienstleister)
                    ->setParameter('allowedIds', $allowedIds)
                    ->getQuery()
                    ->getOneOrNullResult();

                if ($existing) {
                    return true;
                }
            }

            // Check for eigentuemer match (income - Hausgeld payments)
            $eigentuemer = $this->findEigentuemer($transaction['partner'], $weg);
            if ($eigentuemer) {
                $qb = $this->zahlungRepository->createQueryBuilder('z');
                $existing = $qb
                    ->where('z.datum = :datum')
                    ->andWhere('z.betrag = :betrag')
                    ->andWhere('z.eigentuemer = :eigentuemer')
                    ->andWhere('z.id IN (:allowedIds)')
                    ->setParameter('datum', $date)
                    ->setParameter('betrag', $formattedAmount)
                    ->setParameter('eigentuemer', $eigentuemer)
                    ->setParameter('allowedIds', $allowedIds)
                    ->getQuery()
                    ->getOneOrNullResult();

                if ($existing) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<LegacyTransaction> $transactions
     *
     * @return list<PreviewTransaction>
     */
    private function formatPreviewTransactions(array $transactions, Weg $weg): array
    {
        return array_map(function ($transaction) use ($weg) {
            $isIncome = $transaction['amount'] > 0;
            $isDuplicate = $this->isDuplicate($transaction, $weg);

            // If no partner (bank fees), show KSK bank name
            $partner = $transaction['partner'];
            if (empty($partner)) {
                $partner = 'Kreissparkasse MSE';
            }

            return [
                'date' => $transaction['booking_date']->format('d.m.Y'),
                'type' => $transaction['booking_text'],
                'typeClass' => $this->getTypeClass($transaction['booking_text']),
                'partner' => $partner,
                'purpose' => mb_substr($transaction['purpose'], 0, 50) . (mb_strlen($transaction['purpose']) > 50 ? '...' : ''),
                'amount' => $this->formatAmount($transaction['amount']),
                'amountClass' => $isIncome ? 'text-green-600' : 'text-red-600',
                'status' => $isDuplicate ? 'Duplikat' : 'Neu',
                'statusClass' => $isDuplicate ? 'bg-yellow-100 text-yellow-800' : 'bg-green-100 text-green-800',
                'isDuplicate' => $isDuplicate,
            ];
        }, $transactions);
    }

    private function getTypeClass(string $bookingText): string
    {
        return match (true) {
            str_contains($bookingText, 'GUTSCHR') => 'bg-green-100 text-green-800',
            str_contains($bookingText, 'LASTSCHRIFT') => 'bg-red-100 text-red-800',
            str_contains($bookingText, 'DAUERAUFTRAG') => 'bg-blue-100 text-blue-800',
            str_contains($bookingText, 'UEBERWEISUNG') => 'bg-purple-100 text-purple-800',
            str_contains($bookingText, 'ENTGELT') => 'bg-orange-100 text-orange-800',
            default => 'bg-gray-100 text-gray-800',
        };
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 2, ',', '.') . ' €';
    }

    private function findOrCreateDienstleister(string $partnerName, bool $createNew): ?Dienstleister
    {
        if (empty($partnerName)) {
            return null;
        }

        // Check known alias mappings first
        $mappedName = $this->mapKnownAlias($partnerName);
        if ($mappedName !== $partnerName) {
            $dienstleister = $this->dienstleisterRepository->findOneBy(['bezeichnung' => $mappedName]);
            if ($dienstleister) {
                return $dienstleister;
            }
        }

        // Try exact match first
        $dienstleister = $this->dienstleisterRepository->findOneBy(['bezeichnung' => $partnerName]);

        // If no exact match, try fuzzy matching
        if (!$dienstleister) {
            $dienstleister = $this->findSimilarDienstleister($partnerName);
        }

        // Create new if still not found and creation is enabled
        if (!$dienstleister && $createNew) {
            $dienstleister = new Dienstleister();
            $dienstleister->setBezeichnung($partnerName);
            $dienstleister->setArtDienstleister('Bank-Import');

            $this->entityManager->persist($dienstleister);
        }

        return $dienstleister;
    }

    private function mapKnownAlias(string $partnerName): string
    {
        // Map known aliases/variations to canonical names
        $aliases = [
            'BAY.VERSICHERUNGSVERBAND AG' => 'Versicherungskammer Bayern',
            'BAYERISCHER VERSICHERUNGSVERBAND' => 'Versicherungskammer Bayern',
            'STADTENTWAeSSERUNG' => 'Abwasser MSE',
            'STADTENTWÄSSERUNG' => 'Abwasser MSE',
        ];

        return $aliases[$partnerName] ?? $partnerName;
    }

    private function findSimilarDienstleister(string $partnerName): ?Dienstleister
    {
        $allDienstleister = $this->dienstleisterRepository->findAll();
        $normalizedPartner = $this->normalizeString($partnerName);

        $bestMatch = null;
        $bestSimilarity = 0.0;

        foreach ($allDienstleister as $dienstleister) {
            $normalizedExisting = $this->normalizeString($dienstleister->getBezeichnung());

            // Calculate similarity
            $similarity = $this->calculateSimilarity($normalizedPartner, $normalizedExisting);

            if ($similarity > $bestSimilarity && $similarity >= 0.85) {
                $bestSimilarity = $similarity;
                $bestMatch = $dienstleister;
            }
        }

        return $bestMatch;
    }

    private function normalizeString(string $str): string
    {
        // Convert to lowercase
        $str = mb_strtolower($str, 'UTF-8');

        // Replace German umlauts and special characters
        $replacements = [
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ];
        $str = str_replace(array_keys($replacements), array_values($replacements), $str);

        // Remove special characters except spaces, letters, and numbers
        $str = preg_replace('/[^a-z0-9\s]/', '', $str);

        // Remove extra whitespace
        $str = preg_replace('/\s+/', ' ', $str);
        $str = mb_trim($str);

        return $str;
    }

    private function calculateSimilarity(string $str1, string $str2): float
    {
        // Use Levenshtein distance for similarity
        $maxLen = max(mb_strlen($str1), mb_strlen($str2));
        if (0 === $maxLen) {
            return 1.0;
        }

        $distance = levenshtein($str1, $str2);
        $similarity = 1.0 - ($distance / $maxLen);

        // Bonus for substring matches
        if (str_contains($str1, $str2) || str_contains($str2, $str1)) {
            $similarity = max($similarity, 0.9);
        }

        return $similarity;
    }

    /**
     * Find WegEinheit (property owner) by partner name.
     * Matches partner name against miteigentuemer field using fuzzy matching.
     */
    private function findEigentuemer(string $partnerName, Weg $weg): ?\App\Entity\WegEinheit
    {
        $wegEinheitRepository = $this->entityManager->getRepository(\App\Entity\WegEinheit::class);
        $allEinheiten = $wegEinheitRepository->findBy(['weg' => $weg]);

        $normalizedPartner = $this->normalizeString($partnerName);

        $bestMatch = null;
        $bestScore = 0.0;

        foreach ($allEinheiten as $einheit) {
            $normalizedEigentuemer = $this->normalizeString($einheit->getMiteigentuemer());

            // Calculate similarity score
            $score = $this->calculateNameSimilarity($normalizedPartner, $normalizedEigentuemer);

            if ($score > $bestScore && $score >= 0.6) {
                $bestScore = $score;
                $bestMatch = $einheit;
            }
        }

        return $bestMatch;
    }

    /** @return list<int> */
    private function assignedPaymentIds(Weg $weg): array
    {
        $wegId = $weg->getId();
        if (null === $wegId) {
            throw new \InvalidArgumentException('Persisted WEG required');
        }

        return $this->paymentIdsByWeg[$wegId] ??= $this->assignments->sourceIdsForWegs(LegacyWegSource::Zahlung, [$weg]);
    }

    /**
     * Calculate similarity between two names using word matching.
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
                continue; // Skip short words
            }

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

    /** @param LegacyTransaction $transaction */
    private function createZahlung(array $transaction, ?Dienstleister $dienstleister): Zahlung
    {
        $zahlung = new Zahlung();
        $zahlung->setDatum($transaction['booking_date']);
        $zahlung->setBetrag(number_format($transaction['amount'], 2, '.', ''));
        $zahlung->setBezeichnung($transaction['purpose'] ?: $transaction['booking_text']);

        if ($dienstleister) {
            $zahlung->setDienstleister($dienstleister);
        }

        $this->entityManager->persist($zahlung);

        return $zahlung;
    }
}
