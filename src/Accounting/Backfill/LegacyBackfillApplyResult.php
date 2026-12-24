<?php

declare(strict_types=1);

namespace App\Accounting\Backfill;

final readonly class LegacyBackfillApplyResult
{
    private function __construct(public bool $applied, public ?string $targetEntity, public ?int $targetId, public ?string $reasonCode)
    {
    }

    public static function applied(string $targetEntity, int $targetId): self
    {
        if (1 !== preg_match('/^[A-Z][A-Za-z0-9]{0,39}$/D', $targetEntity) || $targetId <= 0) {
            throw new \InvalidArgumentException('A valid canonical target is required.');
        }

        return new self(true, $targetEntity, $targetId, null);
    }

    public static function rejected(string $reasonCode): self
    {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $reasonCode)) {
            throw new \InvalidArgumentException('A safe rejection reason code is required.');
        }

        return new self(false, null, null, $reasonCode);
    }
}
