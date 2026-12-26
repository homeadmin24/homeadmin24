<?php

declare(strict_types=1);

namespace App\Entity;

use App\Accounting\Value\WegMembership;
use App\Accounting\Value\WegMembershipRole;
use App\Repository\WegMembershipRecordRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WegMembershipRecordRepository::class)]
#[ORM\Table(name: 'weg_membership')]
#[ORM\UniqueConstraint(name: 'uniq_weg_membership_user_weg', columns: ['user_id', 'weg_id'])]
#[ORM\Index(name: 'idx_weg_membership_weg_active', columns: ['weg_id', 'active'])]
final class WegMembershipRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $active = true;

    /** @param array<array-key, mixed> $roles */
    public function __construct(User $user, Weg $weg, array $roles)
    {
        $this->user = $user;
        $this->weg = $weg;
        $this->setRoles($roles);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    /** @return list<WegMembershipRole> */
    public function getRoles(): array
    {
        return array_map(static fn (string $role): WegMembershipRole => WegMembershipRole::from($role), $this->roles);
    }

    /** @param array<array-key, mixed> $roles */
    public function setRoles(array $roles): void
    {
        if ([] === $roles || !array_is_list($roles)) {
            throw new \InvalidArgumentException('At least one typed WEG role is required');
        }
        foreach ($roles as $role) {
            if (!$role instanceof WegMembershipRole) {
                throw new \InvalidArgumentException('Typed WEG roles required');
            }
        }
        $this->roles = array_values(array_unique(array_map(static fn (WegMembershipRole $role): string => $role->value, $roles)));
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    public function toSnapshot(): WegMembership
    {
        $userId = $this->user->getId();
        $wegId = $this->weg->getId();
        if (null === $userId || null === $wegId) {
            throw new \LogicException('Persisted user and WEG required');
        }

        return new WegMembership($userId, $wegId, $this->getRoles(), $this->active);
    }
}
