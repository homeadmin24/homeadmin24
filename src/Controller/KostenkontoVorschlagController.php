<?php

declare(strict_types=1);

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\KostenkontoVorschlag;
use App\Entity\User;
use App\Security\LegacyWegAccess;
use App\Service\ZahlungKategorisierungService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Human decision on AI suggestions. Only a confirmation writes the Kostenkonto.
 */
#[Route('/zahlung/kostenkonto-vorschlag/{id}', methods: ['POST'])]
final class KostenkontoVorschlagController extends AbstractController
{
    public function __construct(
        private readonly LegacyWegAccess $wegAccess,
        private readonly EntityManagerInterface $entityManager,
        private readonly ZahlungKategorisierungService $kategorisierungService,
    ) {
    }

    #[Route('/bestaetigen', name: 'app_kostenkonto_vorschlag_bestaetigen')]
    public function bestaetigen(Request $request, KostenkontoVorschlag $vorschlag): Response
    {
        return $this->decide(
            $request,
            $vorschlag,
            fn (User $user) => $this->kategorisierungService->bestaetigeVorschlag($vorschlag, $user),
            'Der KI-Vorschlag wurde bestätigt und das Kostenkonto übernommen.',
        );
    }

    #[Route('/verwerfen', name: 'app_kostenkonto_vorschlag_verwerfen')]
    public function verwerfen(Request $request, KostenkontoVorschlag $vorschlag): Response
    {
        return $this->decide(
            $request,
            $vorschlag,
            static fn (User $user) => $vorschlag->reject($user),
            'Der KI-Vorschlag wurde verworfen. Die Zahlung ist unverändert.',
        );
    }

    /** @param \Closure(User): void $decision */
    private function decide(Request $request, KostenkontoVorschlag $vorschlag, \Closure $decision, string $message): Response
    {
        $this->wegAccess->assertAllowed(LegacyWegSource::Zahlung, $vorschlag->getZahlung()->getId(), AccountingPermission::Write);
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('User required for reviewing a suggestion');
        }

        if (!$this->isCsrfTokenValid('kostenkonto_vorschlag_' . $vorschlag->getId(), $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungültiges CSRF-Token.');

            return $this->redirectToList($request);
        }

        try {
            $decision($user);
            $this->entityManager->flush();
            $this->addFlash('success', $message);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToList($request);
    }

    /** Keeps the list filters, but never follows a referer to another page or host. */
    private function redirectToList(Request $request): Response
    {
        $list = $this->generateUrl('app_zahlung_index');
        $referer = parse_url((string) $request->headers->get('referer'));
        if (\is_array($referer) && isset($referer['query']) && mb_rtrim($referer['path'] ?? '', '/') === mb_rtrim($list, '/')) {
            $list .= '?' . $referer['query'];
        }

        return $this->redirect($list);
    }
}
