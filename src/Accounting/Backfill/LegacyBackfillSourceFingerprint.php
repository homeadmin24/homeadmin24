<?php

declare(strict_types=1);

namespace App\Accounting\Backfill;

use App\Entity\Dokument;
use App\Entity\Rechnung;
use App\Entity\Zahlung;

final class LegacyBackfillSourceFingerprint
{
    public static function invoice(Rechnung $invoice): string
    {
        return self::hash(['invoice', $invoice->getId(), $invoice->getBetragMitSteuern(), $invoice->getDatumLeistung()?->format('Y-m-d'), $invoice->getFaelligkeitsdatum()?->format('Y-m-d')]);
    }

    /** @param list<int> $bankTransactionIds */
    public static function payment(Zahlung $payment, ?int $ownerWegId, ?int $invoiceWegId, array $bankTransactionIds): string
    {
        sort($bankTransactionIds, \SORT_NUMERIC);

        return self::hash(['payment', $payment->getId(), $payment->getBetrag(), $payment->getDatum()?->format('Y-m-d'), $payment->getAbrechnungsjahrZuordnung(), $payment->isSimulation(), $ownerWegId, $invoiceWegId, $bankTransactionIds]);
    }

    public static function document(Dokument $document, ?string $fileHash): string
    {
        return self::hash(['document', $document->getId(), $fileHash, $document->getUploadDatum()?->format('Y-m-d')]);
    }

    /** @param list<mixed> $parts */
    private static function hash(array $parts): string
    {
        return hash('sha256', json_encode($parts, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }
}
