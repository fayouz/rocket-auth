<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Rocket\Core\Entity\User;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A one-time link with which an invited person chooses their password. Only the hash of its token is stored; a new link
 * replaces the previous one.
 */
#[ORM\Entity]
class Invitation
{
    public const TTL = '+7 days';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash = '';

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    public function __construct(User $user)
    {
        $this->id = Uuid::v7();
        $this->user = $user;
        $this->expiresAt = new \DateTimeImmutable('@0');
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /** Returns the new token, shown once. */
    public function renew(\DateTimeImmutable $now): string
    {
        $token = 'rai_'.bin2hex(random_bytes(32));
        $this->tokenHash = self::hash($token);
        $this->expiresAt = $now->modify(self::TTL);

        return $token;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
