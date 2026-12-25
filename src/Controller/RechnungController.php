<?php
// src/Controller/RechnungController.php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Dienstleister;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Form\RechnungType;
use App\Repository\DienstleisterRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\RechnungRepository;
use App\Repository\ZahlungRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/rechnung')]
class RechnungController extends AbstractController
{
    #[Route('/', name: 'app_rechnung_index', methods: ['GET'])]
    public function index(
        Request $request,
        RechnungRepository $rechnungRepository,
        DienstleisterRepository $dienstleisterRepository,
        LegacyWegAccess $wegAccess,
    ): Response {
        // Get filter parameters
        $selectedDienstleister = $request->query->get('dienstleister');
        $selectedAusstehend = $request->query->get('ausstehend');

        // Build query
        $queryBuilder = $rechnungRepository->createQueryBuilder('r')
            ->leftJoin('r.dienstleister', 'd')
            ->orderBy('r.id', 'DESC');

        if ($selectedDienstleister) {
            $queryBuilder->andWhere('r.dienstleister = :dienstleister')
                ->setParameter('dienstleister', $selectedDienstleister);
        }

        if (null !== $selectedAusstehend && '' !== $selectedAusstehend) {
            $queryBuilder->andWhere('r.ausstehend = :ausstehend')
                ->setParameter('ausstehend', (bool) $selectedAusstehend);
        }

        $invoiceIds = $wegAccess->readableSourceIds(LegacyWegSource::Rechnung);
        $rechnungen = [];
        if ([] !== $invoiceIds) {
            $rechnungen = $queryBuilder->andWhere('r.id IN (:allowedIds)')
                ->setParameter('allowedIds', $invoiceIds)
                ->getQuery()->getResult();
        }

        return $this->render('rechnung/index.html.twig', [
            'rechnungen' => $rechnungen,
            'dienstleister' => $dienstleisterRepository->findBy([], ['bezeichnung' => 'ASC']),
            'selectedDienstleister' => $selectedDienstleister,
            'selectedAusstehend' => $selectedAusstehend,
        ]);
    }

    #[Route('/new', name: 'app_rechnung_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, ZahlungRepository $zahlungRepository, WegMembershipAccess $wegAccess, LegacyWegAccess $legacyAccess): Response
    {
        $rechnung = new Rechnung();
        $form = $this->createForm(RechnungType::class, $rechnung);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $weg = $form->get('weg')->getData();
            if (!$weg instanceof Weg) {
                throw $this->createAccessDeniedException('WEG required');
            }
            $wegAccess->assertAllowed($weg, AccountingPermission::Write);
            $zahlungId = $request->request->get('zahlung_id');
            $zahlung = null;
            if ($zahlungId) {
                $zahlung = $zahlungRepository->find($zahlungId);
                if (null === $zahlung) {
                    throw $this->createNotFoundException('Payment not found');
                }
                $paymentWeg = $legacyAccess->assertAllowed(LegacyWegSource::Zahlung, $zahlung->getId(), AccountingPermission::Write);
                if ($paymentWeg->getId() !== $weg->getId()) {
                    throw $this->createAccessDeniedException('Payment belongs to another WEG');
                }
            }
            $entityManager->wrapInTransaction(static function (EntityManagerInterface $manager) use ($rechnung, $weg, $zahlung): void {
                $manager->persist($rechnung);
                $manager->flush();
                $rechnungId = $rechnung->getId();
                if (null === $rechnungId) {
                    throw new \LogicException('Invoice ID missing after persistence');
                }
                $manager->persist(new LegacyWegAssignment(LegacyWegSource::Rechnung, $rechnungId, $weg));
                $zahlung?->setRechnung($rechnung);
            });
            $this->addFlash('success', 'Rechnung wurde erfolgreich erstellt.');

            return $this->redirectToRoute('app_rechnung_index', [], Response::HTTP_SEE_OTHER);
        }

        // Check if this is a modal request
        if ('XMLHttpRequest' === $request->headers->get('X-Requested-With') || $request->query->get('modal')) {
            return $this->render('rechnung/new.html.twig', [
                'rechnung' => $rechnung,
                'form' => $form,
            ]);
        }

        // Redirect to index if accessed directly (template removed)
        return $this->redirectToRoute('app_rechnung_index');
    }

    #[Route('/{id}', name: 'app_rechnung_show', methods: ['GET'])]
    public function show(Request $request, Rechnung $rechnung, LegacyWegAccess $wegAccess): Response
    {
        $wegAccess->assertAllowed(LegacyWegSource::Rechnung, $rechnung->getId(), AccountingPermission::Read);
        // Check if this is a modal request
        if ('XMLHttpRequest' === $request->headers->get('X-Requested-With') || $request->query->get('modal')) {
            return $this->render('rechnung/show.html.twig', [
                'rechnung' => $rechnung,
            ]);
        }

        // Redirect to index if accessed directly (template removed)
        return $this->redirectToRoute('app_rechnung_index');
    }

    #[Route('/{id}/edit', name: 'app_rechnung_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Rechnung $rechnung, EntityManagerInterface $entityManager, LegacyWegAccess $wegAccess): Response
    {
        $weg = $wegAccess->assertAllowed(LegacyWegSource::Rechnung, $rechnung->getId(), AccountingPermission::Write);
        $form = $this->createForm(RechnungType::class, $rechnung, ['assigned_weg' => $weg]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Rechnung wurde erfolgreich aktualisiert.');

            return $this->redirectToRoute('app_rechnung_index', [], Response::HTTP_SEE_OTHER);
        }

        // Check if this is a modal request
        if ('XMLHttpRequest' === $request->headers->get('X-Requested-With') || $request->query->get('modal')) {
            return $this->render('rechnung/edit.html.twig', [
                'rechnung' => $rechnung,
                'form' => $form,
            ]);
        }

        // Redirect to index if accessed directly (template removed)
        return $this->redirectToRoute('app_rechnung_index');
    }

    #[Route('/{id}', name: 'app_rechnung_delete', methods: ['POST'])]
    public function delete(Request $request, Rechnung $rechnung, EntityManagerInterface $entityManager, LegacyWegAccess $wegAccess, LegacyWegAssignmentRepository $assignments): Response
    {
        $wegAccess->assertAllowed(LegacyWegSource::Rechnung, $rechnung->getId(), AccountingPermission::Write);
        if (null !== $entityManager->getRepository(AccountingEntryInvoiceLink::class)->findOneBy(['invoice' => $rechnung])) {
            $this->addFlash('error', 'Zu dieser Rechnung gibt es Buchungen. Bitte dort zuerst zurückweisen oder die Zahlung ändern.');
        } elseif ($this->isCsrfTokenValid('delete', $request->request->get('_token'))) {
            $assignment = $assignments->forSource(LegacyWegSource::Rechnung, $rechnung->getId());
            if (null !== $assignment) {
                $entityManager->remove($assignment);
            }
            $entityManager->remove($rechnung);
            $entityManager->flush();

            $this->addFlash('success', 'Rechnung wurde erfolgreich gelöscht.');
        }

        return $this->redirectToRoute('app_rechnung_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/by-dienstleister/{id}', name: 'app_rechnung_by_dienstleister', methods: ['GET'])]
    public function getByDienstleister(Dienstleister $dienstleister, RechnungRepository $rechnungRepository, LegacyWegAccess $wegAccess): Response
    {
        $invoiceIds = $wegAccess->readableSourceIds(LegacyWegSource::Rechnung);
        $rechnungen = [] === $invoiceIds ? [] : $rechnungRepository->findBy(['dienstleister' => $dienstleister, 'id' => $invoiceIds], ['id' => 'DESC']);

        // Format for JSON response
        $formattedRechnungen = [];
        foreach ($rechnungen as $rechnung) {
            $formattedRechnungen[] = [
                'id' => $rechnung->getId(),
                'information' => $rechnung->getInformation(),
                'rechnungsnummer' => $rechnung->getRechnungsnummer(),
                'betragMitSteuern' => $rechnung->getBetragMitSteuern(),
            ];
        }

        return $this->json(['rechnungen' => $formattedRechnungen]);
    }
}
