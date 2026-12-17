<?php

namespace App\Controller;

use App\Access\Invitations;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Rocket\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Public: an invited person chooses their password, then is signed in. The token is in the body, never in the URL. */
final class InvitationController extends AbstractController
{
    public function __construct(private readonly Invitations $invitations)
    {
    }

    #[Route('/api/invitations/check', name: 'api_invitation_check', methods: ['POST'])]
    public function check(Request $request): JsonResponse
    {
        $user = $this->invitations->find($request->getPayload()->getString('token'));

        return null === $user ? $this->invalid() : $this->json(['email' => $user->getEmail(), 'name' => $user->getDisplayName()]);
    }

    #[Route('/api/invitations/accept', name: 'api_invitation_accept', methods: ['POST'])]
    public function accept(Request $request, JWTTokenManagerInterface $jwt): JsonResponse
    {
        $password = $request->getPayload()->getString('password');
        // Same rule as the accounts (User::$plainPassword); 4096: the limit of the password hashers.
        if (mb_strlen($password) < 12 || \strlen($password) > 4096) {
            return $this->json(['detail' => 'The password must have at least 12 characters.'], 422);
        }
        $user = $this->invitations->accept($request->getPayload()->getString('token'), $password);

        return $user instanceof User ? $this->json(['token' => $jwt->create($user)]) : $this->invalid();
    }

    private function invalid(): JsonResponse
    {
        return $this->json(['detail' => 'This invitation link has expired or was already used.'], 404);
    }
}
