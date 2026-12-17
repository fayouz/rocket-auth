<?php

namespace App\Controller;

use App\OAuth\AuthorizationServer;
use App\OAuth\OAuthException;
use App\Suite\SuiteAppList;
use Rocket\Core\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/** The applications of the suite, for the switcher of every Rocket application in suite mode (rocket-core, SuiteApps). */
final class SuiteAppsController extends AbstractController
{
    public function __construct(private readonly SuiteAppList $apps)
    {
    }

    /** Public: every application. */
    #[Route('/api/suite/apps', name: 'api_suite_apps', methods: ['GET'])]
    public function all(): JsonResponse
    {
        return $this->json($this->apps->all())->setPublic()->setMaxAge(60);
    }

    /** For a confidential client: the applications one of its users may open ("user": their "sub"). */
    #[Route('/oauth/suite/apps', name: 'suite_user_apps', methods: ['GET'])]
    public function forUser(Request $request, AuthorizationServer $server, UserRepository $users): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        try {
            if (!$server->authenticateClient([], $request->getUser(), $request->getPassword())->isConfidential()) {
                throw new OAuthException('invalid_client', 'Only confidential clients can read the applications of a user.', 401);
            }
        } catch (OAuthException $e) {
            return $this->json($e->toArray(), $e->status, $headers);
        }
        $id = $request->query->getString('user');

        return $this->json($this->apps->for(Uuid::isValid($id) ? $users->find($id) : null), headers: $headers);
    }
}
