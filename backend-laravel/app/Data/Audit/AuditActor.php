<?php

namespace App\Data\Audit;

use App\Models\User;
use InvalidArgumentException;

final readonly class AuditActor
{
    private function __construct(
        public string $type,
        public ?string $userId,
        public string $nameSnapshot,
        public ?string $roleSnapshot,
    ) {
    }

    public static function user(User $user): self
    {
        return new self(
            'USER',
            (string) $user->getKey(),
            (string) $user->name,
            self::rolesSnapshot($user),
        );
    }

    public static function system(string $label): self
    {
        return new self('SYSTEM', null, self::requireLabel($label), null);
    }

    public static function installer(string $label, ?User $initiator = null): self
    {
        return new self(
            'INSTALLER',
            $initiator ? (string) $initiator->getKey() : null,
            self::requireLabel($label),
            $initiator ? self::rolesSnapshot($initiator) : null,
        );
    }

    private static function rolesSnapshot(User $user): ?string
    {
        $roles = $user->roles()->pluck('name')->map(fn ($name) => (string) $name)->sort()->values()->all();

        return $roles === [] ? null : implode(',', $roles);
    }

    private static function requireLabel(string $label): string
    {
        $label = trim($label);
        if ($label === '') {
            throw new InvalidArgumentException('Audit actor label must not be empty.');
        }

        return mb_substr($label, 0, 255);
    }
}
