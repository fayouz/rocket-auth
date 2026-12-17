<?php

namespace App\Suite;

use App\Repository\OAuthClientRepository;
use Rocket\Core\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The applications of the switcher: the enabled clients that have an address, and the interface of Rocket Auth. */
final class SuiteAppList
{
    public function __construct(
        private readonly OAuthClientRepository $clients,
        #[Autowire(env: 'FRONTEND_URL')] private readonly string $frontendUrl,
    ) {
    }

    /**
     * @param (\Closure(\App\Entity\OAuthClient): bool)|null $filter
     *
     * @return array{apps: list<array<string, string|null>>, account: string}
     */
    public function all(?\Closure $filter = null): array
    {
        $apps = [];
        foreach ($this->clients->findBy(['enabled' => true], ['name' => 'ASC']) as $client) {
            if (null === $client->getHomeUrl() || (null !== $filter && !$filter($client))) {
                continue;
            }
            $apps[] = [
                'id' => preg_replace('/^rocket-/', '', $client->getClientId()),
                'name' => $client->getName(),
                'url' => $client->getHomeUrl(),
                'icon' => $client->getIcon(),
                'description' => $client->getDescription(),
            ];
        }

        return ['apps' => $apps, 'account' => rtrim($this->frontendUrl, '/')];
    }

    /** What this person may open. Unknown or disabled account: nothing. */
    public function for(?User $user): array
    {
        return $this->all(static fn ($client) => null !== $user && $user->isEnabled() && $client->allowsUser($user));
    }
}
