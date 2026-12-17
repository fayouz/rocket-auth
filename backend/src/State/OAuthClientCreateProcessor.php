<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\OAuthClient;
use Rocket\Core\Enum\UserSource;
use Rocket\Core\Security\ActorContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * New OAuth client: a client ID derived from its name when none is given, and a secret for confidential clients
 * (returned once in the response, as plainSecret).
 *
 * Nobody enters a new application by default: it gets its own group, given to the administrator who creates it. The
 * others are added one by one (Rocket Console, or the groups of the users). "openToEveryone" keeps it open.
 *
 * @implements ProcessorInterface<OAuthClient, OAuthClient>
 */
final class OAuthClientCreateProcessor implements ProcessorInterface
{
    /** @param ProcessorInterface<OAuthClient, OAuthClient> $persist */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private readonly ProcessorInterface $persist,
        private readonly ActorContext $actor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof OAuthClient) {
            if ('' === $data->getClientId()) {
                $slug = strtolower((string) (new AsciiSlugger())->slug($data->getName()));
                $data->setClientId(substr('' === $slug ? 'client' : $slug, 0, 60).'-'.bin2hex(random_bytes(4)));
            }
            if ($data->isConfidential()) {
                $data->rotateSecret();
            }
            // Without users signing in, there is nobody to restrict.
            if ([] === $data->getAllowedGroups() && !$data->isOpenToEveryone() && \in_array('authorization_code', $data->getGrantTypes(), true)) {
                $group = $data->accessGroup();
                $data->setAllowedGroups([$group]);
                $creator = $this->actor->getUser();
                // The groups of the other accounts come from their directory, which would remove this one.
                if (UserSource::Local === $creator?->getSource()) {
                    $creator->setGroups([...$creator->getGroups(), $group]);
                }
            }
        }

        return $this->persist->process($data, $operation, $uriVariables, $context);
    }
}
