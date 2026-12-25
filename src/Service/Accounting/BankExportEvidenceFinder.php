<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Entity\Dokument;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\LegacyWegAssignmentRepository;
use App\Service\DocumentStoragePath;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Finds the row of a stored bank export that belongs to a payment. Read-only; ambiguous rows are never guessed.
 *
 * @phpstan-type BankRow array{locator: string, sha256: string, amount: string, date: string, text: string}
 */
final readonly class BankExportEvidenceFinder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacyWegAssignmentRepository $assignments,
        private string $projectDir,
    ) {
    }

    /**
     * @param list<Zahlung> $payments
     *
     * @return array<int, BankRow> by payment ID
     */
    public function find(Weg $weg, array $payments): array
    {
        $ids = $this->assignments->sourceIdsForWegs(LegacyWegSource::Zahlung, [$weg]);
        if ([] === $ids || [] === $payments) {
            return [];
        }
        // Every payment of the WEG competes for a row, not only the selected ones.
        $groups = [];
        foreach ($this->entityManager->getRepository(Zahlung::class)->findBy(['id' => $ids, 'isSimulation' => false], ['id' => 'ASC']) as $payment) {
            $groups[$payment->getDatum()?->format('Y-m-d') . '|' . $payment->getBetrag()][] = $payment;
        }

        $found = [];
        $documents = $this->entityManager->getRepository(Dokument::class)->findBy(['weg' => $weg, 'kategorie' => 'bank-statements'], ['id' => 'DESC']);
        foreach ($documents as $document) {
            $rows = $this->rows($document);
            foreach ($payments as $payment) {
                $key = $payment->getDatum()?->format('Y-m-d') . '|' . $payment->getBetrag();
                $row = isset($found[(int) $payment->getId()]) ? null : $this->match($payment, $groups[$key] ?? [], $rows[$key] ?? []);
                if (null !== $row) {
                    $found[(int) $payment->getId()] = $row;
                }
            }
        }

        return $found;
    }

    /**
     * @param list<Zahlung> $payments payments with the same date and amount
     * @param list<BankRow> $rows     bank rows with the same date and amount
     *
     * @return BankRow|null
     */
    private function match(Zahlung $payment, array $payments, array $rows): ?array
    {
        $text = $this->normalize((string) $payment->getBezeichnung());
        $samePayments = array_values(array_filter($payments, fn (Zahlung $other): bool => $this->normalize((string) $other->getBezeichnung()) === $text));
        $sameRows = array_values(array_filter($rows, static fn (array $row): bool => $row['text'] === $text));
        if ([] !== $sameRows && \count($sameRows) === \count($samePayments)) {
            foreach ($samePayments as $index => $other) {
                if ($other->getId() === $payment->getId()) {
                    return $sameRows[$index];
                }
            }
        }

        // The text of a payment may have been edited; date and amount are then enough if nothing else fits.
        return 1 === \count($rows) && 1 === \count($payments) && $payments[0]->getId() === $payment->getId() ? $rows[0] : null;
    }

    /** @return array<string, list<BankRow>> by date and amount */
    private function rows(Dokument $document): array
    {
        try {
            $path = DocumentStoragePath::existingFile($this->projectDir, $document->getDateipfad());
        } catch (\InvalidArgumentException) {
            return [];
        }
        $content = null === $path || 'csv' !== mb_strtolower(pathinfo($path, \PATHINFO_EXTENSION)) ? false : file_get_contents($path);
        if (false === $content) {
            return [];
        }
        $sha256 = hash('sha256', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $stream = fopen('php://temp', 'r+');
        if (false === $stream) {
            return [];
        }
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        for ($number = 1; false !== ($row = fgetcsv($stream, 0, ';', '"', '')); ++$number) {
            if (\count($row) < 17 || 'EUR' !== mb_trim((string) $row[15])) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!d.m.y', mb_trim((string) $row[1])) ?: \DateTimeImmutable::createFromFormat('!d.m.Y', mb_trim((string) $row[1]));
            try {
                $amount = Money::fromGerman(mb_trim((string) $row[14]))->toCanonical();
            } catch (\InvalidArgumentException|\OverflowException) {
                continue;
            }
            if (false === $date) {
                continue;
            }
            $day = $date->format('Y-m-d');
            $purpose = mb_trim((string) $row[4]);
            $rows[$day . '|' . $amount][] = [
                'locator' => \sprintf('Dokument %d, Zeile %d', $document->getId(), $number),
                'sha256' => $sha256,
                'amount' => $amount,
                'date' => $day,
                'text' => $this->normalize('' === $purpose ? (string) $row[3] : $purpose),
            ];
        }
        fclose($stream);

        return $rows;
    }

    private function normalize(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }
}
