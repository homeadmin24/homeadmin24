<?php

declare(strict_types=1);

namespace App\Accounting\Value;

enum EvidenceSourceType: string
{
    case DocumentVersion = 'document_version';
    case CsvImport = 'csv_import';
    case Manual = 'manual';
    case Derived = 'derived';
    case LegacyIncomplete = 'legacy_incomplete';
}
