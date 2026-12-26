<?php

declare(strict_types=1);

namespace App\Controller;

use App\Accounting\Exception\OverlappingAccountingPeriod;
use App\Accounting\Value\AccountingPeriodReadiness;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\AccountingPeriodStatusChange;
use App\Repository\Accounting\AccountingPeriodRepository;
use App\Repository\WegRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingPeriodLifecycle;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Shows what keeps a period from being closed and moves it through its status. */
#[Route('/abrechnungsperioden')]
final class AbrechnungsperiodeController extends AbstractController
{
    public function __construct(
        private readonly WegMembershipAccess $wegAccess,
        private readonly AccountingPeriodRepository $periods,
        private readonly WegRepository $wegs,
    ) {
    }

    #[Route('', name: 'app_abrechnungsperiode_index', methods: ['GET'])]
    public function index(AccountingPeriodReadiness $readiness, EntityManagerInterface $entityManager): Response
    {
        $readable = $this->wegAccess->readableWegIds();
        $writable = $this->wegAccess->writableWegIds();
        $rows = [];
        foreach ([] === $readable ? [] : $this->periods->findBy(['weg' => $readable], ['startDate' => 'DESC']) as $period) {
            $closed = AccountingPeriodStatus::Closed === $period->getStatus();
            $rows[] = [
                'period' => $period,
                'blockers' => $closed ? [] : $readiness->blockers($period),
                'writable' => \in_array($period->getWeg()->getId(), $writable, true),
                'changes' => $entityManager->getRepository(AccountingPeriodStatusChange::class)->findBy(['period' => $period], ['id' => 'DESC']),
            ];
        }

        return $this->render('abrechnungsperiode/index.html.twig', [
            'rows' => $rows,
            'writableWegs' => [] === $writable ? [] : $this->wegs->findBy(['id' => $writable]),
        ]);
    }

    #[Route('/neu', name: 'app_abrechnungsperiode_new', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $weg = $this->wegs->find($request->request->getInt('weg'));
        if (null === $weg) {
            throw $this->createNotFoundException();
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        $year = $request->request->getInt('jahr');
        if (!$this->isCsrfTokenValid('abrechnungsperiode_new', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');
        } elseif ($year < 2000 || $year > 2100) {
            $this->addFlash('error', 'Bitte ein gültiges Jahr angeben.');
        } else {
            try {
                $this->periods->createNonOverlapping($weg, new \DateTimeImmutable($year . '-01-01'), new \DateTimeImmutable($year . '-12-31'));
                $this->addFlash('success', 'Die Periode wurde angelegt.');
            } catch (OverlappingAccountingPeriod) {
                $this->addFlash('error', 'Für diesen Zeitraum gibt es bereits eine Periode.');
            }
        }

        return $this->redirectToRoute('app_abrechnungsperiode_index');
    }

    #[Route('/{id}/status', name: 'app_abrechnungsperiode_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function changeStatus(Request $request, AccountingPeriod $period, AccountingPeriodLifecycle $lifecycle): Response
    {
        $this->wegAccess->assertAllowed($period->getWeg(), AccountingPermission::Write);
        $next = AccountingPeriodStatus::tryFrom($request->request->getString('status'));
        $reason = mb_trim($request->request->getString('grund'));
        if (!$this->isCsrfTokenValid('abrechnungsperiode_' . $period->getId(), $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');
        } elseif (null === $next || '' === $reason || mb_strlen($reason) > 1000) {
            $this->addFlash('error', 'Bitte einen Grund mit höchstens 1000 Zeichen angeben.');
        } else {
            try {
                $lifecycle->transition($period, $next, $reason);
                $this->addFlash('success', 'Der Status der Periode wurde geändert.');
            } catch (\App\Accounting\Exception\AccountingPeriodNotReady) {
                $this->addFlash('error', 'Die Periode ist noch nicht vollständig. Die offenen Punkte stehen bei der Periode.');
            } catch (\DomainException) {
                $this->addFlash('error', 'Dieser Statuswechsel ist nicht möglich. Bitte die Seite neu laden.');
            }
        }

        return $this->redirectToRoute('app_abrechnungsperiode_index');
    }
}
