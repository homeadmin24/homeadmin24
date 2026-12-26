<?php

declare(strict_types=1);

namespace App\Accounting\Value;

/**
 * Trusted domain snapshot, not an ORM entity or a client-supplied authorization token.
 */
final readonly class WegMembership
{
    /** @var list<WegMembershipRole> */
    public array $roles;

    /** @param array<array-key, mixed> $roles */
    public function __construct(
        public int $userId,
        public int $wegId,
        array $roles,
        public bool $active = true,
    ) {
        if ($userId <= 0 || $wegId <= 0) {
            throw new \InvalidArgumentException('Persisted positive user and WEG identities required');
        }
        if (!array_is_list($roles)) {
            throw new \InvalidArgumentException('WEG roles must be a list');
        }
        foreach ($roles as $role) {
            if (!$role instanceof WegMembershipRole) {
                throw new \InvalidArgumentException('Typed WEG membership roles required');
            }
        }
        $this->roles = $roles;
    }
}
