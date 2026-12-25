<?php

namespace App\Repository;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\LegacyWegAssignment;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Zahlung>
 */
class ZahlungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Zahlung::class);
    }

    /*
    public function findZahlungenForWegAndYear(int $wegId, int $year): array
    {
        // Create date range for the given year
        $startDate = new \DateTime($year.'-01-01');
        $endDate = new \DateTime($year.'-12-31');

        return $this->createQueryBuilder('z')
            ->join('z.eigentuemer', 'we')
            ->where('we.id = :wegId')
            ->andWhere('z.datum >= :startDate')
            ->andWhere('z.datum <= :endDate')
            ->setParameter('wegId', $wegId)
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->getQuery()
            ->getResult();
    }
    */

    /**
     * Get all payments for a WEG and year (periodengerecht - uses abrechnungsjahrZuordnung).
     *
     * @return Zahlung[]
     */
    public function getPaymentsByWegAndYear(Weg $weg, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-31');

        return $this->scopedPaymentQuery($weg)
            ->andWhere('(z.datum >= :startDate AND z.datum <= :endDate AND z.abrechnungsjahrZuordnung IS NULL) OR z.abrechnungsjahrZuordnung = :year')
            ->andWhere('z.isSimulation = false')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->orderBy('z.datum', 'ASC')
            ->getQuery()->getResult();
    }

    public function findUnassignedByDateAndAmount(\DateTimeInterface $date, string $amount): ?Zahlung
    {
        return $this->createQueryBuilder('z')
            ->andWhere('z.datum = :date')
            ->andWhere('z.betrag = :amount')
            ->andWhere('z.isSimulation = false')
            ->andWhere('z.id NOT IN (SELECT tenant.sourceId FROM ' . LegacyWegAssignment::class . ' tenant WHERE tenant.sourceType = :tenantSource)')
            ->setParameter('date', $date, Types::DATE_MUTABLE)
            ->setParameter('amount', $amount)
            ->setParameter('tenantSource', LegacyWegSource::Zahlung)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Get all payments for a WEG filtered STRICTLY by payment date (Zufluss-/Abfluss-Prinzip).
     *
     * This method ignores abrechnungsjahrZuordnung and only considers the actual payment date.
     * Required for BGH V ZR 271/12 compliant Eigentümer-Abrechnung.
     *
     * @return Zahlung[]
     */
    public function getPaymentsByPaymentDateYear(Weg $weg, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-30'); // 30.12 for Zufluss-/Abfluss

        return $this->scopedPaymentQuery($weg)
            ->andWhere('z.datum >= :startDate AND z.datum <= :endDate')
            ->andWhere('z.isSimulation = false')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->orderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get all payments for a WEG filtered by transaction date year.
     *
     * @return Zahlung[]
     */
    public function getPaymentsByWegAndDateYear(Weg $weg, int $year): array
    {
        return $this->scopedPaymentQuery($weg)
            ->join('z.eigentuemer', 'we')
            ->andWhere('we.weg = :weg')
            ->andWhere('z.abrechnungsjahrZuordnung IS NULL OR z.abrechnungsjahrZuordnung = :year')
            ->setParameter('weg', $weg)
            ->setParameter('year', $year)
            ->orderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get all payments filtered by transaction date year (no WEG filter).
     *
     * @return Zahlung[]
     */
    public function getAllPaymentsByDateYear(Weg $weg, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-31');

        return $this->scopedPaymentQuery($weg)
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('(z.abrechnungsjahrZuordnung = :year OR (z.abrechnungsjahrZuordnung IS NULL AND z.datum BETWEEN :startDate AND :endDate))')
            ->andWhere('z.eigentuemer IS NULL')
            ->andWhere('z.betrag < 0')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->setParameter('year', $year)
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->orderBy('z.kostenkonto', 'ASC')
            ->addOrderBy('z.datum', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get all payments by PAYMENT DATE for Eigentümer (Zufluss-/Abfluss).
     * Filters by datum 01.01 - 30.12 AND abrechnungsjahrZuordnung = year (or NULL).
     *
     * @return Zahlung[]
     */
    public function getAllPaymentsByPaymentDateYear(Weg $weg, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-30'); // 30.12 for BGH V ZR 271/12

        return $this->scopedPaymentQuery($weg)
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum >= :startDate AND z.datum <= :endDate')
            ->andWhere('(z.abrechnungsjahrZuordnung = :year OR z.abrechnungsjahrZuordnung IS NULL)')
            ->andWhere('z.eigentuemer IS NULL')
            ->andWhere('z.betrag < 0')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', (string) $year)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->orderBy('z.kostenkonto', 'ASC')
            ->addOrderBy('z.datum', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get all expense payments by date range (for detail pages).
     * Returns ALL payments in the date range regardless of abrechnungsjahrZuordnung.
     *
     * @return Zahlung[]
     */
    public function getAllExpensesByDateRange(Weg $weg, \DateTimeInterface $startDate, \DateTimeInterface $endDate): array
    {
        return $this->scopedPaymentQuery($weg)
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum >= :startDate AND z.datum <= :endDate')
            ->andWhere('z.eigentuemer IS NULL')
            ->andWhere('z.betrag < 0')
            ->andWhere('z.isSimulation = false')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->orderBy('z.kostenkonto', 'ASC')
            ->addOrderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get summed income/expense for a calendar year (by booking date).
     *
     * @return array{income: float, expense: float}
     */
    public function getPaymentTotalsByDateYear(Weg $weg, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-31');

        $result = $this->scopedPaymentQuery($weg)
            ->leftJoin('z.kostenkonto', 'k')
            ->select(
                'SUM(CASE WHEN z.betrag > 0 THEN z.betrag ELSE 0 END) AS income',
                'SUM(CASE WHEN z.betrag < 0 AND (z.bankkontoTyp != :ruecklage AND (k.kategorisierungsTyp != :ruecklage OR k.kategorisierungsTyp IS NULL)) THEN z.betrag ELSE 0 END) AS expense',
                'SUM(CASE WHEN z.betrag < 0 AND (z.bankkontoTyp = :ruecklage OR k.kategorisierungsTyp = :ruecklage) THEN z.betrag ELSE 0 END) AS reserve_transfer'
            )
            ->andWhere('z.datum >= :startDate')
            ->andWhere('z.datum <= :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('ruecklage', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getSingleResult();

        return [
            'income' => (float) ($result['income'] ?? 0),
            'expense' => (float) ($result['expense'] ?? 0),
            'reserve_transfer' => (float) ($result['reserve_transfer'] ?? 0),
        ];
    }

    /**
     * Get payment summary for Vermoegen page (Hausgeld/Ruecklage).
     *
     * @return array<string, float|array<array-key, float|array<string, float>>> legacy scalar totals plus category/account breakdowns
     */
    public function getVermoegenPaymentSummary(Weg $weg, int $year, ?\DateTimeInterface $endDateOverride = null): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = $endDateOverride ? \DateTime::createFromInterface($endDateOverride) : new \DateTime($year . '-12-31');

        $result = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS hausgeld_income',
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :hausgeld AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS hausgeld_expense',
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :ruecklage AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS ruecklage_income',
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :ruecklage AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS ruecklage_expense',
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND hk.name = :kategorie_hausgeld THEN z.betrag ELSE 0 END) AS hausgeld_income_monthly',
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND hk.name = :kategorie_sonderumlage THEN z.betrag ELSE 0 END) AS hausgeld_income_sonderumlage',
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND hk.name = :kategorie_nachzahlung THEN z.betrag ELSE 0 END) AS hausgeld_income_nachzahlung',
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :hausgeld AND hk.name = :kategorie_erstattung THEN z.betrag ELSE 0 END) AS hausgeld_income_erstattung',
                'SUM(CASE WHEN k.kategorisierungsTyp = :ruecklage_typ AND z.zahlungTyp = :ruecklage_zufuehrung THEN ABS(z.betrag) ELSE 0 END) AS ruecklage_transfer_in',
                'SUM(CASE WHEN k.kategorisierungsTyp = :ruecklage_typ AND z.zahlungTyp = :ruecklage_aufloesung THEN ABS(z.betrag) ELSE 0 END) AS ruecklage_transfer_out'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('(z.abrechnungsjahrZuordnung = :year OR (z.abrechnungsjahrZuordnung IS NULL AND z.datum BETWEEN :startDate AND :endDate))')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage', 'ruecklage')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_hausgeld', Zahlungskategorie::NAME_HAUSGELD_ZAHLUNG)
            ->setParameter('kategorie_sonderumlage', Zahlungskategorie::NAME_SONDERUMLAGE)
            ->setParameter('kategorie_nachzahlung', Zahlungskategorie::NAME_NACHZAHLUNG)
            ->setParameter('kategorie_erstattung', 'Rückzahlung an Eigentümer')
            ->setParameter('ruecklage_zufuehrung', 'ruecklage_zufuehrung')
            ->setParameter('ruecklage_aufloesung', 'ruecklage_aufloesung')
            ->getQuery()
            ->getSingleResult();

        $paidNotAssignedResult = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :hausgeld AND z.abrechnungsjahrZuordnung IS NOT NULL AND z.abrechnungsjahrZuordnung != :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS paid_not_assigned_expense',
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND z.abrechnungsjahrZuordnung IS NOT NULL AND z.abrechnungsjahrZuordnung != :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS paid_not_assigned_income'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getSingleResult();

        $paidNotAssignedExpensePrev = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :hausgeld AND z.abrechnungsjahrZuordnung < :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS paid_not_assigned_expense_prev_year'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getSingleResult();

        $paidNotAssignedExpenseNext = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :hausgeld AND z.abrechnungsjahrZuordnung > :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS paid_not_assigned_expense_next_year'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getSingleResult();

        $paidNotAssignedIncomePrev = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND z.abrechnungsjahrZuordnung < :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS paid_not_assigned_income_prev_year'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getSingleResult();

        $paidNotAssignedIncomeNext = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag > 0 AND z.bankkontoTyp = :hausgeld AND z.abrechnungsjahrZuordnung > :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) THEN z.betrag ELSE 0 END) AS paid_not_assigned_income_next_year'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getSingleResult();

        $nettoDateResult = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.bankkontoTyp = :hausgeld AND z.betrag > 0 AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) AND (hk.name IS NULL OR hk.name != :kategorie_umbuchung) THEN z.betrag ELSE 0 END) AS hausgeld_income_date',
                'SUM(CASE WHEN z.bankkontoTyp = :hausgeld AND z.betrag < 0 AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) AND (hk.name IS NULL OR hk.name != :kategorie_umbuchung) THEN z.betrag ELSE 0 END) AS hausgeld_expense_date',
                'SUM(CASE WHEN z.bankkontoTyp = :hausgeld AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) AND (hk.name IS NULL OR hk.name != :kategorie_umbuchung) THEN z.betrag ELSE 0 END) AS hausgeld_netto_date'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getSingleResult();

        $paidNotAssignedIncomeRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag > 0')
            ->andWhere('z.abrechnungsjahrZuordnung IS NOT NULL AND z.abrechnungsjahrZuordnung != :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $paidNotAssignedIncomeNextRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag > 0')
            ->andWhere('z.abrechnungsjahrZuordnung > :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $paidNotAssignedExpenseRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag < 0')
            ->andWhere('z.abrechnungsjahrZuordnung IS NOT NULL AND z.abrechnungsjahrZuordnung != :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $paidNotAssignedExpensePrevRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag < 0')
            ->andWhere('z.abrechnungsjahrZuordnung < :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $paidNotAssignedExpenseNextRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag < 0')
            ->andWhere('z.abrechnungsjahrZuordnung > :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $dateIncomeRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag > 0')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $dateExpenseRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.datum BETWEEN :startDate AND :endDate')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag < 0')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $abjIncomeResult = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.bankkontoTyp = :hausgeld AND z.betrag > 0 AND z.abrechnungsjahrZuordnung = :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) AND (hk.name IS NULL OR hk.name != :kategorie_umbuchung) THEN z.betrag ELSE 0 END) AS hausgeld_income_abj',
                'SUM(CASE WHEN z.bankkontoTyp = :hausgeld AND z.betrag < 0 AND z.abrechnungsjahrZuordnung = :year AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) AND (hk.name IS NULL OR hk.name != :kategorie_umbuchung) THEN z.betrag ELSE 0 END) AS hausgeld_expense_abj'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getSingleResult();

        $abjIncomeRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag > 0')
            ->andWhere('z.abrechnungsjahrZuordnung = :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $abjExpenseRows = $this->scopedPaymentQuery($weg)
            ->select('hk.name AS kategorie', 'k.bezeichnung AS kostenkonto', 'SUM(z.betrag) AS betrag')
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag < 0')
            ->andWhere('z.abrechnungsjahrZuordnung = :year')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->andWhere('hk.name != :kategorie_umbuchung OR hk.name IS NULL')
            ->groupBy('hk.name, k.bezeichnung')
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getResult();

        $paidNotAssignedIncomeByCategory = [];
        $paidNotAssignedIncomeGutschriftByKostenkonto = [];
        foreach ($paidNotAssignedIncomeRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $paidNotAssignedIncomeByCategory[$category] = ($paidNotAssignedIncomeByCategory[$category] ?? 0.0) + $amount;
            if ('Gutschrift Dienstleister' === $category) {
                $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
                if (null !== $label) {
                    $paidNotAssignedIncomeGutschriftByKostenkonto[$label] = ($paidNotAssignedIncomeGutschriftByKostenkonto[$label] ?? 0.0) + $amount;
                }
            }
        }

        $paidNotAssignedIncomeNextByCategory = [];
        $paidNotAssignedIncomeNextGutschriftByKostenkonto = [];
        foreach ($paidNotAssignedIncomeNextRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $paidNotAssignedIncomeNextByCategory[$category] = ($paidNotAssignedIncomeNextByCategory[$category] ?? 0.0) + $amount;
            if ('Gutschrift Dienstleister' === $category) {
                $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
                if (null !== $label) {
                    $paidNotAssignedIncomeNextGutschriftByKostenkonto[$label] = ($paidNotAssignedIncomeNextGutschriftByKostenkonto[$label] ?? 0.0) + $amount;
                }
            }
        }

        $paidNotAssignedExpenseByCategory = [];
        foreach ($paidNotAssignedExpenseRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $paidNotAssignedExpenseByCategory[$category] = ($paidNotAssignedExpenseByCategory[$category] ?? 0.0) + (float) ($row['betrag'] ?? 0);
        }

        $paidNotAssignedExpensePrevByCategory = [];
        $paidNotAssignedExpensePrevByKostenkonto = [];
        foreach ($paidNotAssignedExpensePrevRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $paidNotAssignedExpensePrevByCategory[$category] = ($paidNotAssignedExpensePrevByCategory[$category] ?? 0.0) + $amount;
            $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
            if (null !== $label) {
                $paidNotAssignedExpensePrevByKostenkonto[$category][$label] = ($paidNotAssignedExpensePrevByKostenkonto[$category][$label] ?? 0.0) + $amount;
            }
        }

        $paidNotAssignedExpenseNextByCategory = [];
        $paidNotAssignedExpenseNextByKostenkonto = [];
        foreach ($paidNotAssignedExpenseNextRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $paidNotAssignedExpenseNextByCategory[$category] = ($paidNotAssignedExpenseNextByCategory[$category] ?? 0.0) + $amount;
            $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
            if (null !== $label) {
                $paidNotAssignedExpenseNextByKostenkonto[$category][$label] = ($paidNotAssignedExpenseNextByKostenkonto[$category][$label] ?? 0.0) + $amount;
            }
        }

        $dateIncomeByCategory = [];
        $dateIncomeGutschriftByKostenkonto = [];
        foreach ($dateIncomeRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $dateIncomeByCategory[$category] = ($dateIncomeByCategory[$category] ?? 0.0) + $amount;
            if ('Gutschrift Dienstleister' === $category) {
                $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
                if (null !== $label) {
                    $dateIncomeGutschriftByKostenkonto[$label] = ($dateIncomeGutschriftByKostenkonto[$label] ?? 0.0) + $amount;
                }
            }
        }

        $dateExpenseByCategory = [];
        $dateExpenseByKostenkonto = [];
        foreach ($dateExpenseRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $dateExpenseByCategory[$category] = ($dateExpenseByCategory[$category] ?? 0.0) + $amount;
            $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
            if (null !== $label) {
                $dateExpenseByKostenkonto[$category][$label] = ($dateExpenseByKostenkonto[$category][$label] ?? 0.0) + $amount;
            }
        }

        $abjIncomeByCategory = [];
        $abjIncomeGutschriftByKostenkonto = [];
        foreach ($abjIncomeRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $abjIncomeByCategory[$category] = ($abjIncomeByCategory[$category] ?? 0.0) + $amount;
            if ('Gutschrift Dienstleister' === $category) {
                $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
                if (null !== $label) {
                    $abjIncomeGutschriftByKostenkonto[$label] = ($abjIncomeGutschriftByKostenkonto[$label] ?? 0.0) + $amount;
                }
            }
        }

        $abjExpenseByCategory = [];
        $abjExpenseByKostenkonto = [];
        foreach ($abjExpenseRows as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $category = $row['kategorie'];
            $amount = (float) ($row['betrag'] ?? 0);
            $abjExpenseByCategory[$category] = ($abjExpenseByCategory[$category] ?? 0.0) + $amount;
            $label = $this->normalizeKostenkontoLabel($row['kostenkonto'] ?? null);
            if (null !== $label) {
                $abjExpenseByKostenkonto[$category][$label] = ($abjExpenseByKostenkonto[$category][$label] ?? 0.0) + $amount;
            }
        }

        $expenseYearResult = $this->scopedPaymentQuery($weg)
            ->select(
                'SUM(CASE WHEN z.betrag < 0 AND z.bankkontoTyp = :hausgeld AND (k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ) AND (hk.name IS NULL OR hk.name != :kategorie_umbuchung) THEN z.betrag ELSE 0 END) AS hausgeld_expense_year'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('(z.abrechnungsjahrZuordnung = :year OR (z.abrechnungsjahrZuordnung IS NULL AND z.datum BETWEEN :startDate AND :endDate))')
            ->setParameter('year', $year)
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->getQuery()
            ->getSingleResult();

        $incomeByCategoryResult = $this->scopedPaymentQuery($weg)
            ->select(
                'hk.name AS kategorie',
                'SUM(z.betrag) AS betrag'
            )
            ->leftJoin('z.kostenkonto', 'k')
            ->leftJoin('z.hauptkategorie', 'hk')
            ->andWhere('(z.abrechnungsjahrZuordnung = :year OR (z.abrechnungsjahrZuordnung IS NULL AND z.datum BETWEEN :startDate AND :endDate))')
            ->andWhere('z.bankkontoTyp = :hausgeld')
            ->andWhere('z.betrag > 0')
            ->andWhere('hk.name != :kategorie_umbuchung')
            ->andWhere('k.kategorisierungsTyp IS NULL OR k.kategorisierungsTyp != :ruecklage_typ')
            ->groupBy('hk.name')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('hausgeld', 'hausgeld')
            ->setParameter('kategorie_umbuchung', Zahlungskategorie::NAME_UMBUCHUNG)
            ->setParameter('ruecklage_typ', \App\Entity\KategorisierungsTyp::RUECKLAGENZUFUEHRUNG)
            ->getQuery()
            ->getResult();

        $incomeByCategory = [];
        foreach ($incomeByCategoryResult as $row) {
            if (!isset($row['kategorie'])) {
                continue;
            }
            $incomeByCategory[$row['kategorie']] = (float) ($row['betrag'] ?? 0);
        }

        $transferIn = (float) ($result['ruecklage_transfer_in'] ?? 0);
        $transferOut = (float) ($result['ruecklage_transfer_out'] ?? 0);
        $hausgeldIncome = (float) ($result['hausgeld_income'] ?? 0);
        $hausgeldExpense = (float) ($expenseYearResult['hausgeld_expense_year'] ?? 0);
        $ruecklageIncome = (float) ($result['ruecklage_income'] ?? 0);
        $ruecklageExpense = (float) ($result['ruecklage_expense'] ?? 0);
        $hausgeldMonthlyIncome = (float) ($result['hausgeld_income_monthly'] ?? 0);
        $hausgeldSonderumlageIncome = (float) ($result['hausgeld_income_sonderumlage'] ?? 0);
        $hausgeldNachzahlungIncome = (float) ($result['hausgeld_income_nachzahlung'] ?? 0);
        $hausgeldErstattung = (float) ($result['hausgeld_income_erstattung'] ?? 0);
        $paidNotAssignedExpense = (float) ($paidNotAssignedResult['paid_not_assigned_expense'] ?? 0);
        $paidNotAssignedIncome = (float) ($paidNotAssignedResult['paid_not_assigned_income'] ?? 0);
        $paidNotAssignedExpensePrevYear = (float) ($paidNotAssignedExpensePrev['paid_not_assigned_expense_prev_year'] ?? 0);
        $paidNotAssignedExpenseNextYear = (float) ($paidNotAssignedExpenseNext['paid_not_assigned_expense_next_year'] ?? 0);
        $paidNotAssignedIncomePrevYear = (float) ($paidNotAssignedIncomePrev['paid_not_assigned_income_prev_year'] ?? 0);
        $paidNotAssignedIncomeNextYear = (float) ($paidNotAssignedIncomeNext['paid_not_assigned_income_next_year'] ?? 0);
        $hausgeldNettoDate = (float) ($nettoDateResult['hausgeld_netto_date'] ?? 0);
        $hausgeldIncomeDate = (float) ($nettoDateResult['hausgeld_income_date'] ?? 0);
        $hausgeldExpenseDate = (float) ($nettoDateResult['hausgeld_expense_date'] ?? 0);
        $hausgeldIncomeAbj = (float) ($abjIncomeResult['hausgeld_income_abj'] ?? 0);
        $hausgeldExpenseAbj = (float) ($abjIncomeResult['hausgeld_expense_abj'] ?? 0);

        if ($transferIn > 0) {
            $hausgeldExpense -= $transferIn;
            $ruecklageIncome += $transferIn;
        }
        if ($transferOut > 0) {
            $hausgeldIncome += $transferOut;
            $ruecklageExpense -= $transferOut;
        }

        return [
            'hausgeld_income' => $hausgeldIncome,
            'hausgeld_expense' => $hausgeldExpense,
            'hausgeld_income_monthly' => $hausgeldMonthlyIncome,
            'hausgeld_income_sonderumlage' => $hausgeldSonderumlageIncome,
            'hausgeld_income_nachzahlung' => $hausgeldNachzahlungIncome,
            'hausgeld_income_erstattung' => $hausgeldErstattung,
            'hausgeld_income_by_category' => $incomeByCategory,
            'ruecklage_income' => $ruecklageIncome,
            'ruecklage_expense' => $ruecklageExpense,
            'paid_not_assigned_expense' => $paidNotAssignedExpense,
            'paid_not_assigned_income' => $paidNotAssignedIncome,
            'paid_not_assigned_expense_prev_year' => $paidNotAssignedExpensePrevYear,
            'paid_not_assigned_expense_next_year' => $paidNotAssignedExpenseNextYear,
            'paid_not_assigned_income_prev_year' => $paidNotAssignedIncomePrevYear,
            'paid_not_assigned_income_next_year' => $paidNotAssignedIncomeNextYear,
            'hausgeld_netto_date' => $hausgeldNettoDate,
            'hausgeld_income_date' => $hausgeldIncomeDate,
            'hausgeld_expense_date' => $hausgeldExpenseDate,
            'hausgeld_income_abj' => $hausgeldIncomeAbj,
            'hausgeld_expense_abj' => $hausgeldExpenseAbj,
            'paid_not_assigned_expense_by_category' => $paidNotAssignedExpenseByCategory,
            'paid_not_assigned_income_by_category' => $paidNotAssignedIncomeByCategory,
            'hausgeld_income_date_by_category' => $dateIncomeByCategory,
            'hausgeld_expense_date_by_category' => $dateExpenseByCategory,
            'paid_not_assigned_expense_prev_year_by_category' => $paidNotAssignedExpensePrevByCategory,
            'paid_not_assigned_expense_next_year_by_category' => $paidNotAssignedExpenseNextByCategory,
            'hausgeld_income_gutschrift_by_kostenkonto' => $dateIncomeGutschriftByKostenkonto,
            'paid_not_assigned_income_gutschrift_by_kostenkonto' => $paidNotAssignedIncomeGutschriftByKostenkonto,
            'hausgeld_expense_date_by_kostenkonto' => $dateExpenseByKostenkonto,
            'paid_not_assigned_expense_prev_year_by_kostenkonto' => $paidNotAssignedExpensePrevByKostenkonto,
            'paid_not_assigned_expense_next_year_by_kostenkonto' => $paidNotAssignedExpenseNextByKostenkonto,
            'paid_not_assigned_income_next_year_by_category' => $paidNotAssignedIncomeNextByCategory,
            'paid_not_assigned_income_next_year_gutschrift_by_kostenkonto' => $paidNotAssignedIncomeNextGutschriftByKostenkonto,
            'hausgeld_income_abj_by_category' => $abjIncomeByCategory,
            'hausgeld_expense_abj_by_category' => $abjExpenseByCategory,
            'hausgeld_income_abj_gutschrift_by_kostenkonto' => $abjIncomeGutschriftByKostenkonto,
            'hausgeld_expense_abj_by_kostenkonto' => $abjExpenseByKostenkonto,
        ];
    }

    /**
     * Get owner payments for a specific unit and year.
     *
     * @return Zahlung[]
     */
    public function getOwnerPaymentsByYear(\App\Entity\WegEinheit $einheit, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-31');

        return $this->scopedPaymentQuery($einheit->getWeg())
            ->andWhere('(z.datum >= :startDate AND z.datum <= :endDate AND z.abrechnungsjahrZuordnung IS NULL) OR z.abrechnungsjahrZuordnung = :year')
            ->andWhere('z.isSimulation = false')
            ->andWhere('z.betrag > 0') // Only positive payments (income)
            ->andWhere('z.eigentuemer = :eigentuemer')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('year', $year)
            ->setParameter('eigentuemer', $einheit)
            ->orderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get owner payments by payment date (Zufluss-/Abfluss-Prinzip).
     * Returns all income payments linked to the owner within the date range.
     *
     * @return Zahlung[]
     */
    public function getOwnerPaymentsByPaymentDate(\App\Entity\WegEinheit $einheit, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-31');

        return $this->getOwnerPaymentsByPaymentDateRange($einheit, $startDate, $endDate);
    }

    /**
     * Get owner payments by payment date in an inclusive date range (Zufluss-/Abfluss-Prinzip).
     *
     * @return Zahlung[]
     */
    public function getOwnerPaymentsByPaymentDateRange(\App\Entity\WegEinheit $einheit, \DateTimeInterface $startDate, \DateTimeInterface $endDate): array
    {
        return $this->scopedPaymentQuery($einheit->getWeg())
            ->andWhere('z.datum >= :startDate AND z.datum <= :endDate')
            ->andWhere('z.isSimulation = false')
            ->andWhere('z.betrag > 0') // Only positive payments (income)
            ->andWhere('z.eigentuemer = :eigentuemer')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('eigentuemer', $einheit)
            ->orderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Get WEG-level income payments by payment date (not linked to any owner).
     *
     * @return Zahlung[]
     */
    public function getWegLevelIncomeByPaymentDate(Weg $weg, int $year): array
    {
        $startDate = new \DateTime($year . '-01-01');
        $endDate = new \DateTime($year . '-12-31');

        return $this->getWegLevelIncomeByPaymentDateRange($weg, $startDate, $endDate);
    }

    /**
     * Get WEG-level income payments by payment date in an inclusive date range.
     *
     * @return Zahlung[]
     */
    public function getWegLevelIncomeByPaymentDateRange(Weg $weg, \DateTimeInterface $startDate, \DateTimeInterface $endDate): array
    {
        return $this->scopedPaymentQuery($weg)
            ->andWhere('z.datum >= :startDate AND z.datum <= :endDate')
            ->andWhere('z.isSimulation = false')
            ->andWhere('z.betrag > 0') // Only positive payments (income)
            ->andWhere('z.eigentuemer IS NULL') // WEG-level, not linked to owner
            ->andWhere('z.bankkontoTyp = :bankkontoTyp')
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('bankkontoTyp', 'hausgeld')
            ->orderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<int> $allowedIds
     *
     * @return Zahlung[]
     */
    public function findUncategorizedForIds(array $allowedIds): array
    {
        if ([] === $allowedIds) {
            return [];
        }

        return $this->createQueryBuilder('z')
            ->leftJoin('z.hauptkategorie', 'k')
            ->where('(z.hauptkategorie IS NULL OR z.kostenkonto IS NULL)')
            ->andWhere('(k.name IS NULL OR k.name != :umbuchung)')
            ->andWhere('z.id IN (:allowedIds)')
            ->setParameter('umbuchung', 'Umbuchung')
            ->setParameter('allowedIds', $allowedIds)
            ->orderBy('z.datum', 'DESC')
            ->getQuery()->getResult();
    }

    /**
     * Find payments with flexible filtering including date range.
     *
     * @param array<string, mixed> $criteria
     * @param list<int>            $allowedIds
     *
     * @return Zahlung[]
     */
    public function findByFilters(array $criteria, array $allowedIds, ?\DateTimeInterface $startDate = null, ?\DateTimeInterface $endDate = null): array
    {
        if ([] === $allowedIds) {
            return [];
        }
        $qb = $this->createQueryBuilder('z');
        $qb->andWhere('z.id IN (:allowedIds)')->setParameter('allowedIds', $allowedIds);

        // Apply simple criteria filters
        foreach ($criteria as $field => $value) {
            if (null !== $value && '' !== $value) {
                $qb->andWhere("z.{$field} = :{$field}")
                   ->setParameter($field, $value);
            }
        }

        // Apply date range filter
        if (null !== $startDate) {
            $qb->andWhere('z.datum >= :startDate')
               ->setParameter('startDate', $startDate);
        }
        if (null !== $endDate) {
            $qb->andWhere('z.datum <= :endDate')
               ->setParameter('endDate', $endDate);
        }

        return $qb->orderBy('z.datum', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Find Zahlungen by WEG and date range (for Vermögensabgrenzung).
     *
     * Includes both:
     * - Unit-specific payments (filtered by eigentuemer.weg)
     * - WEG-wide payments (eigentuemer IS NULL)
     *
     * @return Zahlung[]
     */
    public function findByWegAndDateRange(Weg $weg, \DateTimeInterface $startDate, \DateTimeInterface $endDate, string $bankkontoTyp = 'hausgeld'): array
    {
        return $this->scopedPaymentQuery($weg)
            ->leftJoin('z.eigentuemer', 'we')
            ->andWhere('(we.weg = :weg OR z.eigentuemer IS NULL)')
            ->andWhere('z.datum >= :startDate')
            ->andWhere('z.datum <= :endDate')
            ->andWhere('z.bankkontoTyp = :bankkontoTyp')
            ->andWhere('z.isSimulation = false')
            ->setParameter('weg', $weg)
            ->setParameter('startDate', $startDate, Types::DATE_MUTABLE)
            ->setParameter('endDate', $endDate, Types::DATE_MUTABLE)
            ->setParameter('bankkontoTyp', $bankkontoTyp)
            ->orderBy('z.datum', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function createWegScopedQueryBuilder(Weg $weg): QueryBuilder
    {
        return $this->scopedPaymentQuery($weg);
    }

    private function scopedPaymentQuery(Weg $weg): QueryBuilder
    {
        if (null === $weg->getId()) {
            throw new \InvalidArgumentException('Persisted WEG required for payment query');
        }

        return $this->createQueryBuilder('z')
            ->andWhere('z.id IN (SELECT tenant.sourceId FROM ' . LegacyWegAssignment::class . ' tenant WHERE tenant.sourceType = :tenantSource AND tenant.weg = :tenantWeg)')
            ->setParameter('tenantSource', LegacyWegSource::Zahlung)
            ->setParameter('tenantWeg', $weg);
    }

    private function normalizeKostenkontoLabel(?string $label): ?string
    {
        if (null === $label) {
            return null;
        }
        $label = preg_replace('/^\s*\d+\s*/', '', $label);
        $label = mb_trim($label ?? '');

        return '' === $label ? null : $label;
    }
}
