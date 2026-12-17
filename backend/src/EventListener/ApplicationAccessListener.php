<?php

namespace App\EventListener;

use App\Entity\OAuthClient;
use App\OAuth\BackchannelLogout;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Rocket\Core\Entity\User;

/**
 * Groups changed, on a user (by an administrator or the directory) or on an application: whoever loses the access to an
 * application is signed out of it, without waiting for the end of their session.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ApplicationAccessListener
{
    /** @var list<array{string, OAuthClient}> */
    private array $pending = [];

    public function __construct(private readonly BackchannelLogout $logout)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            $changes = $uow->getEntityChangeSet($entity);
            if ($entity instanceof User && isset($changes['groups'])) {
                foreach ($this->logout->clientsOf($entity) as $client) {
                    $this->collect($entity, $client);
                }
            } elseif ($entity instanceof OAuthClient && isset($changes['allowedGroups'])) {
                foreach ($this->logout->usersOf($entity) as $user) {
                    $this->collect($user, $entity);
                }
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as [$userId, $client]) {
            $this->logout->application($userId, $client);
        }
    }

    private function collect(User $user, OAuthClient $client): void
    {
        if (!$client->allowsUser($user)) {
            $this->pending[] = [(string) $user->getId(), $client];
        }
    }
}
