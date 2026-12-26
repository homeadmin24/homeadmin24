<?php

namespace App\Repository;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Zahlung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Rechnung>
 */
class RechnungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Rechnung::class);
    }

    /**
     * @return array<int, array{
     *   id: int,
     *   amount: string|null,
     *   dueDate: \DateTimeInterface|null,
     *   serviceDate: \DateTimeInterface|null,
     *   outstanding: bool|null,
     *   docYear: int|null,
     *   docUpload: \DateTimeInterface|null,
     *   paymentDate: \DateTimeInterface|null
     * }>
     */
    public function getInvoiceStatusRowsForWegYear(int $wegId): array
    {
        return $this->createQueryBuilder('r')
            ->select('r.id AS id')
            ->addSelect('r.betragMitSteuern AS amount')
            ->addSelect('r.faelligkeitsdatum AS dueDate')
            ->addSelect('r.datumLeistung AS serviceDate')
            ->addSelect('r.ausstehend AS outstanding')
            ->addSelect('MAX(d.abrechnungsJahr) AS docYear')
            ->addSelect('MAX(d.uploadDatum) AS docUpload')
            ->addSelect('MAX(z.datum) AS paymentDate')
            ->innerJoin(LegacyWegAssignment::class, 'tenant', 'WITH', 'tenant.sourceId = r.id AND tenant.sourceType = :invoiceSource')
            ->leftJoin('r.dokumente', 'd', 'WITH', 'd.weg = :wegId')
            ->leftJoin(Zahlung::class, 'z', 'WITH', 'z.rechnung = r AND z.id IN (SELECT paymentTenant.sourceId FROM ' . LegacyWegAssignment::class . ' paymentTenant WHERE paymentTenant.sourceType = :paymentSource AND paymentTenant.weg = :wegId)')
            ->leftJoin('z.eigentuemer', 'unit')
            ->leftJoin('unit.weg', 'ownerWeg')
            ->where('tenant.weg = :wegId')
            ->andWhere('(d.id IS NOT NULL OR ownerWeg.id = :wegId)')
            ->groupBy('r.id')
            ->setParameter('wegId', $wegId)
            ->setParameter('invoiceSource', LegacyWegSource::Rechnung)
            ->setParameter('paymentSource', LegacyWegSource::Zahlung)
            ->getQuery()
            ->getResult();
    }
}
