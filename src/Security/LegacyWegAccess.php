<?php

declare(strict_types=1);

namespace App\Security;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Weg;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegRepository;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class LegacyWegAccess
{
    public function __construct(
        private WegMembershipAccess $membershipAccess,
        private LegacyWegAssignmentRepository $assignments,
        private WegRepository $wegs,
    ) {
    }

    public function assertAllowed(LegacyWegSource $type, ?int $sourceId, AccountingPermission $permission): Weg
    {
        if (null === $sourceId || $sourceId <= 0) {
            throw new AccessDeniedException('Persisted source ID required');
        }
        $assignment = $this->assignments->forSource($type, $sourceId);
        if (null === $assignment) {
            throw new AccessDeniedException('Explicit WEG assignment required');
        }
        $weg = $assignment->getWeg();
        $this->membershipAccess->assertAllowed($weg, $permission);

        return $weg;
    }

    /** @return list<int> */
    public function readableSourceIds(LegacyWegSource $type): array
    {
        return $this->sourceIdsForWegIds($type, $this->membershipAccess->readableWegIds());
    }

    /** @return list<int> */
    public function writableSourceIds(LegacyWegSource $type): array
    {
        return $this->sourceIdsForWegIds($type, $this->membershipAccess->writableWegIds());
    }

    /**
     * @param list<int> $wegIds
     *
     * @return list<int>
     */
    private function sourceIdsForWegIds(LegacyWegSource $type, array $wegIds): array
    {
        if ([] === $wegIds) {
            return [];
        }
        $wegs = $this->wegs->findBy(['id' => $wegIds]);

        return $this->assignments->sourceIdsForWegs($type, $wegs);
    }
}
