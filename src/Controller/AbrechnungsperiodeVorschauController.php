<?php

declare(strict_types=1);

namespace App\Controller;

use App\Accounting\Exception\PeriodTakeoverConflict;
use App\Accounting\Value\AccountingPermission;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\HgaInputVersionBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Creates input versions of a period and links to the previews calculated from them. */
#[Route('/abrechnungsperioden/{id}/vorschau', requirements: ['id' => '\d+'])]
final class AbrechnungsperiodeVorschauController extends AbstractController
{
    public function __construct(
        private readonly WegMembershipAccess $wegAccess,
        private readonly HgaInputVersionBuilder $versions,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'app_abrechnungsperiode_vorschau', methods: ['GET'])]
    public function index(AccountingPeriod $period): Response
    {
        $weg = $period->getWeg();
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Read);
        $gaps = [];
        $unavailable = null;
        try {
            $gaps = $this->versions->gaps($period);
        } catch (PeriodTakeoverConflict $conflict) {
            $unavailable = $conflict->getMessage();
        }
        $rows = [];
        foreach ($this->entityManager->getRepository(AccountingHgaInputSnapshot::class)->findBy(['period' => $period], ['id' => 'DESC']) as $version) {
            $payload = $version->getPayload();
            $rows[] = [
                'version' => $version,
                'units' => $payload['tables']['weg_einheit'] ?? [],
                'payments' => \count($payload['accounting_payments'] ?? []),
                'blockers' => $payload['blockers'] ?? [],
            ];
        }

        return $this->render('abrechnungsperiode/vorschau.html.twig', [
            'period' => $period,
            'gaps' => $gaps,
            'unavailable' => $unavailable,
            'versions' => $rows,
            'editable' => \in_array($weg->getId(), $this->wegAccess->writableWegIds(), true),
        ]);
    }

    #[Route('', name: 'app_abrechnungsperiode_vorschau_create', methods: ['POST'])]
    public function create(Request $request, AccountingPeriod $period, LoggerInterface $logger): Response
    {
        $this->wegAccess->assertAllowed($period->getWeg(), AccountingPermission::Write);
        $id = $period->getId();
        if (!$this->isCsrfTokenValid('abrechnungsperiode_' . $id, $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');
        } else {
            $newest = $this->entityManager->getRepository(AccountingHgaInputSnapshot::class)->findOneBy(['period' => $period], ['id' => 'DESC'])?->getId() ?? 0;
            try {
                $version = $this->versions->create($period);
                $this->addFlash('success', $version->getId() > $newest ? 'Die Vorschau wurde erzeugt.' : \sprintf('Dieser Stand ist schon als Version %d gespeichert.', $version->getId()));
            } catch (AccessDeniedException $denied) {
                throw $denied;
            } catch (PeriodTakeoverConflict $conflict) {
                $this->addFlash('error', $conflict->getMessage());
            } catch (\DomainException|\InvalidArgumentException|\RuntimeException $error) {
                $logger->error('HGA preview could not be created.', ['period' => $id, 'exception' => $error]);
                $this->addFlash('error', 'Aus den aktuellen Daten lässt sich keine Vorschau berechnen. Es wurde nichts gespeichert.');
            }
        }

        return $this->redirectToRoute('app_abrechnungsperiode_vorschau', ['id' => $id], Response::HTTP_SEE_OTHER);
    }
}
