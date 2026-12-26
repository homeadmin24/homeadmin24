<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\WegMembershipRole;
use App\Entity\Dokument;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\DokumentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\DokumentWegVoter;
use App\Security\WegMembershipAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class DokumentWegVoterTest extends TestCase
{
    public function testDownloadRequiresDocumentWegMembership(): void
    {
        $user = $this->user(7);
        $wegA = $this->weg(11);
        $wegB = $this->weg(12);
        $document = new Dokument();
        $document->setWeg($wegB);
        $membership = new WegMembershipRecord($user, $wegA, [WegMembershipRole::Admin]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter($user, $membership)->vote($this->token(), $document, [DokumentWegVoter::READ]));
    }

    public function testRequestRouteIdIsResolvedAndWritePermissionIsChecked(): void
    {
        $user = $this->user(7);
        $weg = $this->weg(11);
        $document = new Dokument();
        $document->setWeg($weg);
        $membership = new WegMembershipRecord($user, $weg, [WegMembershipRole::Viewer]);
        $documents = $this->createMock(DokumentRepository::class);
        $documents->method('find')->with(19)->willReturn($document);
        $request = new Request();
        $request->attributes->set('id', '19');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter($user, $membership, $documents)->vote($this->token(), $request, [DokumentWegVoter::READ]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter($user, $membership, $documents)->vote($this->token(), $request, [DokumentWegVoter::WRITE]));
    }

    private function voter(User $user, ?WegMembershipRecord $membership, ?DokumentRepository $documents = null): DokumentWegVoter
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn($membership);

        return new DokumentWegVoter(new WegMembershipAccess($security, $memberships), $documents ?? $this->createMock(DokumentRepository::class));
    }

    private function token(): TokenInterface
    {
        return $this->createMock(TokenInterface::class);
    }

    private function user(int $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('isActive')->willReturn(true);

        return $user;
    }

    private function weg(int $id): Weg
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn($id);

        return $weg;
    }
}
