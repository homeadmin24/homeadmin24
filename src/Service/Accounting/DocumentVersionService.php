<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\DocumentVersionConflict;
use App\Accounting\Value\AccountingPermission;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Dokument;
use App\Entity\User;
use App\Repository\Accounting\DocumentVersionRepository;
use App\Security\WegMembershipAccess;
use App\Service\DocumentStoragePath;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class DocumentVersionService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private DocumentVersionRepository $versions,
        private DocumentVersionStorage $storage,
        private string $projectDir,
    ) {
    }

    public function createVersion(Dokument $document, int $version): DocumentVersion
    {
        if ($version < 1 || null === $document->getId()) {
            throw new \InvalidArgumentException('A persisted document and positive version are required.');
        }
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted user is required to create a document version.');
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $storedFile = null;
        $hash = null;
        try {
            $this->entityManager->lock($document, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($document);
            $weg = $document->getWeg();
            if (null === $weg || null === $weg->getId()) {
                throw new AccessDeniedException('An explicit persisted document WEG is required.');
            }
            $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
            $existing = $this->versions->forDocumentVersion($document, $version);
            $source = DocumentStoragePath::requireExistingFile($this->projectDir, $document->getDateipfad());
            $hash = hash_file('sha256', $source);
            $size = filesize($source);
            $mimeType = (new \finfo(\FILEINFO_MIME_TYPE))->file($source);
            if (false === $hash || false === $size || false === $mimeType) {
                throw new \RuntimeException('Could not read source document metadata.');
            }
            if (null !== $existing && $existing->getSha256() !== $hash) {
                throw new DocumentVersionConflict('An immutable document version already exists with different bytes.');
            }
            $storedFile = $this->storage->store($source, $document->getId(), $version, $hash);
            if (null !== $existing) {
                $connection->commit();

                return $existing;
            }

            $documentVersion = new DocumentVersion($document, $weg, $version, $hash, $storedFile->storageKey, $mimeType, $size, new \DateTimeImmutable(), $actor);
            $this->entityManager->persist($documentVersion);
            $this->entityManager->flush();
            $connection->commit();

            return $documentVersion;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if (null !== $storedFile && $storedFile->created && null !== $hash) {
                try {
                    $this->storage->removeIfHashMatches($storedFile->storageKey, $hash);
                } catch (\Throwable) {
                    // Preserve the persistence failure; any orphan is still content-addressed and isolated.
                }
            }
            throw $exception;
        }
    }
}
