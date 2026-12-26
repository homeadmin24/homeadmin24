<?php

declare(strict_types=1);

namespace App\Security;

use App\Accounting\Value\AccountingPermission;
use App\Entity\Dokument;
use App\Repository\DokumentRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** @extends Voter<string, Dokument|Request> */
final class DokumentWegVoter extends Voter
{
    public const READ = 'DOCUMENT_WEG_READ';
    public const WRITE = 'DOCUMENT_WEG_WRITE';

    public function __construct(private WegMembershipAccess $wegAccess, private DokumentRepository $documents)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof Dokument || $subject instanceof Request)
            && \in_array($attribute, [self::READ, self::WRITE], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($subject instanceof Request) {
            $id = filter_var($subject->attributes->get('id'), \FILTER_VALIDATE_INT);
            $subject = false === $id || $id <= 0 ? null : $this->documents->find($id);
        }
        if (!$subject instanceof Dokument || null === $subject->getWeg()) {
            return false;
        }
        try {
            $this->wegAccess->assertAllowed(
                $subject->getWeg(),
                self::WRITE === $attribute ? AccountingPermission::Write : AccountingPermission::Read,
            );

            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }
}
