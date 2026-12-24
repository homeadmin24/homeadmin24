<?php
// src/Controller/ZahlungDeleteController.php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Zahlung;
use App\Repository\LegacyWegAssignmentRepository;
use App\Security\LegacyWegAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/zahlung')]
class ZahlungDeleteController extends AbstractController
{
    #[Route('/{id}', name: 'app_zahlung_delete', methods: ['POST'])]
    public function delete(Request $request, Zahlung $zahlung, EntityManagerInterface $entityManager, LegacyWegAccess $wegAccess, LegacyWegAssignmentRepository $assignments): Response
    {
        $wegAccess->assertAllowed(LegacyWegSource::Zahlung, $zahlung->getId(), AccountingPermission::Write);
        if ($this->isCsrfTokenValid('delete', $request->request->get('_token'))) {
            $assignment = $assignments->forSource(LegacyWegSource::Zahlung, $zahlung->getId());
            if (null !== $assignment) {
                $entityManager->remove($assignment);
            }
            $entityManager->remove($zahlung);
            $entityManager->flush();

            $this->addFlash('success', 'Zahlung wurde erfolgreich gelöscht.');
        }

        return $this->redirectToRoute('app_zahlung_index');
    }
}
