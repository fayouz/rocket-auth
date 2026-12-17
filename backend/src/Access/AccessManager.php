<?php

namespace App\Access;

use App\Entity\OAuthClient;
use App\OAuth\AuthorizationServer;
use App\OAuth\OAuthException;
use App\Repository\OAuthClientRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Rocket\Core\Entity\User;
use Rocket\Core\Enum\UserSource;
use Rocket\Core\Repository\UserRepository;
use Rocket\Core\Security\Roles;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Who may use which application, managed from another brick (Rocket Console). Two conditions: the calling client has
 * the right to manage the access (set by an administrator here), and it acts for a person who is an administrator of
 * Rocket Auth. Being an administrator of the brick is not enough: groups also give administrator rights elsewhere.
 */
final class AccessManager
{
    public function __construct(
        private readonly AuthorizationServer $server,
        private readonly OAuthClientRepository $clients,
        private readonly UserRepository $users,
        private readonly Invitations $invitations,
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return User the administrator the client acts for */
    public function authorize(?string $clientId, #[\SensitiveParameter] ?string $secret, ?string $actorId): User
    {
        $client = $this->server->authenticateClient([], $clientId, $secret);
        if (!$client->isConfidential() || !$client->isAccessManager()) {
            throw new OAuthException('access_denied', 'This application cannot manage the access.', 403);
        }
        $actor = $this->findUser((string) $actorId);
        if (null === $actor || !$actor->isEnabled() || !\in_array(Roles::ADMIN, $actor->getRoles(), true)) {
            throw new OAuthException('access_denied', 'Only an administrator of Rocket Auth can manage the access.', 403);
        }

        return $actor;
    }

    /** @return array{apps: list<array<string, mixed>>, users: list<array<string, mixed>>} */
    public function overview(): array
    {
        $apps = array_map($this->app(...), $this->clients->findBy([], ['name' => 'ASC']));
        $users = array_map($this->user(...), $this->users->findBy([], ['lastName' => 'ASC', 'firstName' => 'ASC', 'email' => 'ASC']));

        return ['apps' => $apps, 'users' => $users];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function updateApp(User $actor, string $clientId, array $body): array
    {
        $client = $this->clients->findOneBy(['clientId' => $clientId]) ?? throw new OAuthException('not_found', 'Unknown application.', 404);
        $client->setAllowedGroups($this->strings($body, 'allowedGroups', true));
        $this->save($client);
        $this->logger->info('Access: groups of the application {client} set by {actor}.', ['client' => $clientId, 'actor' => (string) $actor->getId(), 'groups' => $client->getAllowedGroups()]);

        return $this->app($client);
    }

    /**
     * Adds and removes groups, rather than replacing them: two people can work at the same time.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function updateUser(User $actor, string $id, array $body): array
    {
        $user = $this->findUser($id) ?? throw new OAuthException('not_found', 'Unknown user.', 404);
        if (UserSource::Local !== $user->getSource()) {
            throw new OAuthException('groups_managed_elsewhere', 'The groups of this account come from its directory.', 409);
        }
        $user->setGroups([...array_diff($user->getGroups(), $this->strings($body, 'remove')), ...$this->strings($body, 'add')]);
        $this->save($user);
        $this->logger->info('Access: groups of the user {user} set by {actor}.', ['user' => $id, 'actor' => (string) $actor->getId(), 'groups' => $user->getGroups()]);

        return $this->user($user);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{user: array<string, mixed>, invitation: array{url: string, expiresAt: string}}
     */
    public function invite(User $actor, array $body): array
    {
        $string = static fn (string $key): ?string => \is_string($body[$key] ?? null) && '' !== trim($body[$key]) ? trim($body[$key]) : null;
        $user = (new User())->setEmail($string('email') ?? '')->setFirstName($string('firstName'))->setLastName($string('lastName'))->setGroups($this->strings($body, 'groups'));
        if (null !== $this->users->findOneBy(['email' => $user->getEmail()])) {
            throw new OAuthException('account_exists', 'An account already uses this email address.', 409);
        }
        $this->save($user);
        $this->logger->info('Access: user {user} invited by {actor}.', ['user' => (string) $user->getId(), 'actor' => (string) $actor->getId()]);

        return ['user' => $this->user($user), 'invitation' => $this->invitations->link($user)];
    }

    /** @return array{url: string, expiresAt: string} */
    public function renewInvitation(string $id): array
    {
        return $this->invitations->link($this->findUser($id) ?? throw new OAuthException('not_found', 'Unknown user.', 404));
    }

    private function findUser(string $id): ?User
    {
        return Uuid::isValid($id) ? $this->users->find($id) : null;
    }

    private function save(User|OAuthClient $entity): void
    {
        $violations = $this->validator->validate($entity);
        if (\count($violations) > 0) {
            // Nothing must be written by a later flush.
            if ($this->em->contains($entity)) {
                $this->em->refresh($entity);
            }
            throw new OAuthException('invalid_request', \sprintf('%s: %s', $violations[0]->getPropertyPath(), $violations[0]->getMessage()), 422);
        }
        $this->em->persist($entity);
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private function strings(array $body, string $key, bool $required = false): array
    {
        $value = $body[$key] ?? ($required ? null : []);
        if (!\is_array($value) || array_filter($value, is_string(...)) !== $value) {
            throw new OAuthException('invalid_request', \sprintf('%s must be a list of groups.', $key), 422);
        }

        return array_values($value);
    }

    /** @return array<string, mixed> */
    private function app(OAuthClient $client): array
    {
        return [
            'clientId' => $client->getClientId(),
            'name' => $client->getName(),
            'description' => $client->getDescription(),
            'url' => $client->getHomeUrl(),
            'icon' => $client->getIcon(),
            'enabled' => $client->isEnabled(),
            'allowedGroups' => $client->getAllowedGroups(),
        ];
    }

    /** @return array<string, mixed> */
    private function user(User $user): array
    {
        return [
            'id' => (string) $user->getId(),
            'email' => $user->getEmail(),
            'name' => $user->getDisplayName(),
            'enabled' => $user->isEnabled(),
            'admin' => \in_array(Roles::ADMIN, $user->getRoles(), true),
            'groups' => $user->getGroups(),
            'groupsEditable' => UserSource::Local === $user->getSource(),
            'invited' => Invitations::isPending($user),
        ];
    }
}
