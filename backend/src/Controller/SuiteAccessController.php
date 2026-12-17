<?php

namespace App\Controller;

use App\Access\AccessManager;
use App\OAuth\OAuthException;
use Rocket\Core\Entity\User;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Access to the applications, for the brick that manages it (Rocket Console). The client authenticates with its secret
 * (client_secret_basic) and names the administrator it acts for in X-Rocket-Actor (their "sub"). See AccessManager.
 */
#[Route('/oauth/suite/access')]
final class SuiteAccessController
{
    public function __construct(private readonly AccessManager $access)
    {
    }

    #[Route('', name: 'suite_access', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        return $this->handle($request, fn () => $this->access->overview());
    }

    #[Route('/apps/{clientId}', name: 'suite_access_app', methods: ['PATCH'])]
    public function app(Request $request, string $clientId): JsonResponse
    {
        return $this->handle($request, fn (User $actor) => $this->access->updateApp($actor, $clientId, $request->toArray()));
    }

    #[Route('/users', name: 'suite_access_invite', methods: ['POST'])]
    public function invite(Request $request): JsonResponse
    {
        return $this->handle($request, fn (User $actor) => $this->access->invite($actor, $request->toArray()), 201);
    }

    #[Route('/users/{id}', name: 'suite_access_user', methods: ['PATCH'])]
    public function user(Request $request, string $id): JsonResponse
    {
        return $this->handle($request, fn (User $actor) => $this->access->updateUser($actor, $id, $request->toArray()));
    }

    #[Route('/users/{id}/invitation', name: 'suite_access_invitation', methods: ['POST'])]
    public function invitation(Request $request, string $id): JsonResponse
    {
        return $this->handle($request, fn () => $this->access->renewInvitation($id));
    }

    /** @param \Closure(User): array<string, mixed> $action */
    private function handle(Request $request, \Closure $action, int $status = 200): JsonResponse
    {
        try {
            $actor = $this->access->authorize($request->getUser(), $request->getPassword(), $request->headers->get('X-Rocket-Actor'));
            $data = $action($actor);
        } catch (OAuthException $e) {
            [$data, $status] = [$e->toArray(), $e->status];
        } catch (JsonException) {
            [$data, $status] = [['error' => 'invalid_request', 'error_description' => 'A JSON body is required.'], 400];
        }

        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
