<?php

namespace App\Access;

use App\Entity\Invitation;
use App\OAuth\OAuthException;
use Doctrine\ORM\EntityManagerInterface;
use Rocket\Core\Entity\User;
use Rocket\Core\Enum\UserSource;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Invites people who have no account: the account exists at once (so its groups can be set), without a password until
 * the person opens the link. Nothing is sent: whoever invites passes the link on.
 */
final class Invitations
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'FRONTEND_URL')] private readonly string $frontendUrl,
    ) {
    }

    /**
     * A new link. Only for an account that never had a password: this is not a password reset.
     *
     * @return array{url: string, expiresAt: string}
     */
    public function link(User $user): array
    {
        if (!self::isPending($user)) {
            throw new OAuthException('invitation_not_allowed', 'This account is already in use.', 409);
        }
        $invitation = $this->em->getRepository(Invitation::class)->findOneBy(['user' => $user]) ?? new Invitation($user);
        $token = $invitation->renew($this->clock->now());
        $this->em->persist($invitation);
        $this->em->flush();

        // In the fragment: never sent to a server, so never in its logs.
        return ['url' => rtrim($this->frontendUrl, '/').'/invitation#'.$token, 'expiresAt' => $invitation->getExpiresAt()->format(\DATE_ATOM)];
    }

    public static function isPending(User $user): bool
    {
        return UserSource::Local === $user->getSource() && null === $user->getPassword();
    }

    public function find(#[\SensitiveParameter] string $token): ?User
    {
        $invitation = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => Invitation::hash($token)]);
        if (null === $invitation || $invitation->isExpired($this->clock->now()) || !$invitation->getUser()->isEnabled() || !self::isPending($invitation->getUser())) {
            return null;
        }

        return $invitation->getUser();
    }

    public function accept(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): ?User
    {
        $user = $this->find($token);
        if (null === $user) {
            return null;
        }
        $user->setPassword($this->hasher->hashPassword($user, $password));
        $this->em->remove($this->em->getRepository(Invitation::class)->findOneBy(['user' => $user]));
        $this->em->flush();

        return $user;
    }
}
