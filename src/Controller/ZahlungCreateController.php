<?php
// src/Controller/ZahlungCreateController.php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\LegacyWegAssignment;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Form\ZahlungType;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/zahlung')]
class ZahlungCreateController extends AbstractController
{
    #[Route('/new', name: 'app_zahlung_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, WegMembershipAccess $wegAccess, LegacyWegAccess $legacyAccess): Response
    {
        $zahlung = new Zahlung();
        // Set default date to today
        $zahlung->setDatum(new \DateTime());

        $form = $this->createForm(ZahlungType::class, $zahlung);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $weg = $form->get('weg')->getData();
            if (!$weg instanceof Weg) {
                throw $this->createAccessDeniedException('WEG required');
            }
            $wegAccess->assertAllowed($weg, AccountingPermission::Write);
            if (null !== $zahlung->getEigentuemer() && $zahlung->getEigentuemer()->getWeg()?->getId() !== $weg->getId()) {
                throw $this->createAccessDeniedException('Unit belongs to another WEG');
            }
            if (null !== $zahlung->getRechnung()) {
                $rechnungWeg = $legacyAccess->assertAllowed(LegacyWegSource::Rechnung, $zahlung->getRechnung()->getId(), AccountingPermission::Read);
                if ($rechnungWeg->getId() !== $weg->getId()) {
                    throw $this->createAccessDeniedException('Invoice belongs to another WEG');
                }
            }
            $entityManager->wrapInTransaction(static function (EntityManagerInterface $manager) use ($zahlung, $weg): void {
                $manager->persist($zahlung);
                $manager->flush();
                $zahlungId = $zahlung->getId();
                if (null === $zahlungId) {
                    throw new \LogicException('Payment ID missing after persistence');
                }
                $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $zahlungId, $weg));
            });

            $this->addFlash('success', 'Zahlung wurde erfolgreich erstellt.');

            // If it's an AJAX request, return a simple success response
            if ($request->isXmlHttpRequest()) {
                return $this->json(['success' => true]);
            }

            return $this->redirectToRoute('app_zahlung_index');
        }

        return $this->render('zahlung/new.html.twig', [
            'form' => $form->createView(),
        ]);
    }
}
