<?php

namespace App\Controller;

use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Zahlung;
use App\Security\LegacyWegAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/zahlung')]
class ZahlungShowController extends AbstractController
{
    #[Route('/{id}', name: 'app_zahlung_show', methods: ['GET'])]
    public function show(Zahlung $zahlung, LegacyWegAccess $wegAccess): Response
    {
        $wegAccess->assertAllowed(LegacyWegSource::Zahlung, $zahlung->getId(), AccountingPermission::Read);

        return $this->render('zahlung/show.html.twig', [
            'zahlung' => $zahlung,
        ]);
    }
}
