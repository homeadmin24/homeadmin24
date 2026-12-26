<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\DocumentVersion;
use App\Entity\Dokument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DocumentVersion> */
class DocumentVersionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentVersion::class);
    }

    public function forDocumentVersion(Dokument $document, int $version): ?DocumentVersion
    {
        return $this->findOneBy(['document' => $document, 'version' => $version]);
    }
}
