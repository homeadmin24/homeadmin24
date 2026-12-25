<?php

declare(strict_types=1);

namespace App\Repository;

use App\Accounting\Value\ReviewStatus;
use App\Entity\Kostenkonto;
use App\Entity\KostenkontoVorschlag;
use App\Entity\Zahlung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<KostenkontoVorschlag>
 */
class KostenkontoVorschlagRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, KostenkontoVorschlag::class);
    }

    public function hasOpen(Zahlung $zahlung): bool
    {
        return null !== $zahlung->getId()
            && null !== $this->findOneBy(['zahlung' => $zahlung, 'status' => ReviewStatus::Proposed]);
    }

    public function wasRejected(Zahlung $zahlung, Kostenkonto $kostenkonto): bool
    {
        return null !== $zahlung->getId()
            && null !== $this->findOneBy(['zahlung' => $zahlung, 'kostenkonto' => $kostenkonto, 'status' => ReviewStatus::Rejected]);
    }

    /**
     * Open suggestions of payments that still have no Kostenkonto.
     *
     * @param array<Zahlung> $zahlungen
     *
     * @return array<int, KostenkontoVorschlag> indexed by payment ID
     */
    public function openByZahlungId(array $zahlungen): array
    {
        if ([] === $zahlungen) {
            return [];
        }
        /** @var list<KostenkontoVorschlag> $vorschlaege */
        $vorschlaege = $this->createQueryBuilder('v')
            ->addSelect('k')
            ->join('v.zahlung', 'z')
            ->join('v.kostenkonto', 'k')
            ->where('v.zahlung IN (:zahlungen)')
            ->andWhere('v.status = :status')
            ->andWhere('z.kostenkonto IS NULL')
            ->setParameter('zahlungen', array_map(static fn (Zahlung $zahlung): ?int => $zahlung->getId(), $zahlungen))
            ->setParameter('status', ReviewStatus::Proposed)
            ->orderBy('v.id', 'ASC')
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($vorschlaege as $vorschlag) {
            $byId[(int) $vorschlag->getZahlung()->getId()] = $vorschlag;
        }

        return $byId;
    }
}
