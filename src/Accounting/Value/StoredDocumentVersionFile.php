<?php

declare(strict_types=1);

namespace App\Accounting\Value;

final readonly class StoredDocumentVersionFile
{
    public function __construct(public string $storageKey, public bool $created)
    {
    }
}
