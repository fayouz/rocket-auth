<?php

namespace App\OAuth;

use App\Entity\AuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\RefreshToken;
use App\Message\SendBackchannelLogout;
use Doctrine\ORM\EntityManagerInterface;
use Rocket\Core\Entity\User;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Ends the sign-ins of a user in the applications:
 * - signing out of Rocket Auth: the sign-ins made during that session (sid), every one when the session has no sid;
 * - account disabled or deleted: every sign-in;
 * - access to an application lost (groups): the sign-ins to that application.
 * Refresh tokens are revoked here; the applications that declared a back-channel logout URI get a logout token.
 */
class BackchannelLogout
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
    ) {
    }

    /** The user signed out of the Rocket Auth session $sid (null: unknown session, all of them). */
    public function session(string $userId, ?string $sid): void
    {
        $this->revokeRefreshTokens($userId, $sid);
        $this->notify($this->clientIds($userId, $sid), $userId, $sid);
    }

    /**
     * The account is disabled or deleted: every sign-in ends.
     *
     * @param list<string>|null $clientIds computed before a deletion (which removes the records), else now
     */
    public function user(string $userId, ?array $clientIds = null): void
    {
        $this->revokeRefreshTokens($userId, null);
        $this->notify($clientIds ?? $this->clientIds($userId, null), $userId, null);
    }

    /** The user may no longer use this application. */
    public function application(string $userId, OAuthClient $client): void
    {
        $this->revokeRefreshTokens($userId, null, $client);
        if ($client->isEnabled() && null !== $client->getBackchannelLogoutUri()) {
            $this->notify([$client->getClientId()], $userId, null);
        }
    }

    /** @return list<OAuthClient> the applications the user signed in to */
    public function clientsOf(User $user): array
    {
        return $this->signedIn(OAuthClient::class, 'client', 'user', $user->getId());
    }

    /** @return list<User> the users who signed in to the application */
    public function usersOf(OAuthClient $client): array
    {
        return $this->signedIn(User::class, 'user', 'client', $client->getId());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function signedIn(string $class, string $select, string $by, Uuid $id): array
    {
        return $this->em->createQueryBuilder()
            ->select('e')
            ->from($class, 'e')
            ->where(\sprintf('e.id IN (SELECT IDENTITY(a.%s) FROM %s a WHERE IDENTITY(a.%s) = :id)', $select, AuthorizationCode::class, $by))
            ->orWhere(\sprintf('e.id IN (SELECT IDENTITY(r.%s) FROM %s r WHERE IDENTITY(r.%s) = :id)', $select, RefreshToken::class, $by))
            ->setParameter('id', $id, 'uuid')
            ->getQuery()->getResult();
    }

    /**
     * The applications (client IDs) the user signed in to, in this session or in any, that receive logout tokens.
     *
     * @return list<string>
     */
    public function clientIds(string $userId, ?string $sid): array
    {
        $ids = [];
        foreach ([AuthorizationCode::class, RefreshToken::class] as $entity) {
            $qb = $this->em->createQueryBuilder()
                ->select('DISTINCT c.clientId')
                ->from($entity, 't')
                ->join('t.client', 'c')
                ->where('IDENTITY(t.user) = :user')
                ->andWhere('c.backchannelLogoutUri IS NOT NULL')
                ->andWhere('c.enabled = true')
                ->setParameter('user', Uuid::fromString($userId), 'uuid');
            if (null !== $sid) {
                $qb->andWhere('t.sid = :sid')->setParameter('sid', $sid);
            }
            array_push($ids, ...array_column($qb->getQuery()->getScalarResult(), 'clientId'));
        }

        return array_values(array_unique($ids));
    }

    /** @param list<string> $clientIds */
    public function notify(array $clientIds, string $userId, ?string $sid): void
    {
        foreach ($clientIds as $clientId) {
            $this->bus->dispatch(new SendBackchannelLogout($clientId, $userId, $sid));
        }
    }

    private function revokeRefreshTokens(string $userId, ?string $sid, ?OAuthClient $client = null): void
    {
        $qb = $this->em->createQueryBuilder()
            ->update(RefreshToken::class, 't')
            ->set('t.revokedAt', ':now')
            ->where('IDENTITY(t.user) = :user')
            ->andWhere('t.revokedAt IS NULL')
            ->setParameter('now', $this->clock->now(), 'datetime_immutable')
            ->setParameter('user', Uuid::fromString($userId), 'uuid');
        if (null !== $sid) {
            $qb->andWhere('t.sid = :sid')->setParameter('sid', $sid);
        }
        if (null !== $client) {
            $qb->andWhere('IDENTITY(t.client) = :client')->setParameter('client', $client->getId(), 'uuid');
        }
        $qb->getQuery()->execute();
    }
}
