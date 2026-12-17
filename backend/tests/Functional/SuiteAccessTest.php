<?php

namespace App\Tests\Functional;

use App\Entity\Invitation;
use App\Entity\OAuthClient;
use App\Tests\ApiTestTrait;
use Rocket\Core\Entity\User;
use Rocket\Core\Enum\UserSource;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The access managed from Rocket Console, the invitations, and the applications of one person. */
final class SuiteAccessTest extends WebTestCase
{
    use ApiTestTrait;

    private const SECRET = 'a-demo-client-secret-long-enough';
    private const PASSWORD = 'a-long-enough-test-password';

    private User $admin;

    private function prepare(): void
    {
        $this->admin = $this->createUser('admin@example.org', ['ROLE_ADMIN']);
        $this->oauthClient('rocket-console')->setAccessManager(true);
        $this->oauthClient('rocket-workshop', ['atelier']);
        $this->em()->flush();
    }

    public function testOnlyTheManagerActingForAnAdministrator(): void
    {
        $this->prepare();
        $alice = $this->createUser('alice@example.org');

        $this->access('GET', client: 'rocket-workshop');
        $this->assertStatus(403);
        $this->access('GET', actor: (string) $alice->getId());
        $this->assertStatus(403);
        $this->access('GET', actor: '');
        $this->assertStatus(403);
        $this->access('GET', secret: 'not-the-secret');
        $this->assertStatus(401);
        $this->access('PATCH', '/users/'.$alice->getId(), ['add' => ['rocket-admins']], actor: (string) $alice->getId());
        $this->assertStatus(403);

        $overview = $this->access('GET');
        $this->assertStatus(200);
        self::assertSame(['rocket-console', 'rocket-workshop'], array_column($overview['apps'], 'clientId'));
        self::assertSame(['atelier'], $overview['apps'][1]['allowedGroups']);
        self::assertEqualsCanonicalizing(['admin@example.org', 'alice@example.org'], array_column($overview['users'], 'email'));
        self::assertStringNotContainsString('ecret', (string) $this->client->getResponse()->getContent());
    }

    public function testGroupsOfAnApplicationAndOfAUser(): void
    {
        $this->prepare();
        $alice = $this->createUser('alice@example.org')->setGroups(['ventes']);
        $this->em()->flush();

        $app = $this->access('PATCH', '/apps/rocket-workshop', ['allowedGroups' => ['ventes', 'atelier']]);
        $this->assertStatus(200);
        self::assertSame(['ventes', 'atelier'], $app['allowedGroups']);
        $this->access('PATCH', '/apps/unknown', ['allowedGroups' => []]);
        $this->assertStatus(404);
        // A missing list must not open the application to everyone.
        $this->access('PATCH', '/apps/rocket-workshop', []);
        $this->assertStatus(422);

        $user = $this->access('PATCH', '/users/'.$alice->getId(), ['add' => ['atelier'], 'remove' => ['ventes', 'absent']]);
        $this->assertStatus(200);
        self::assertSame(['atelier'], $user['groups']);
        $this->access('PATCH', '/users/'.$alice->getId(), ['add' => [str_repeat('x', 101)]]);
        $this->assertStatus(422);

        $this->em()->find(User::class, $alice->getId())->setSource(UserSource::Ldap);
        $this->em()->flush();
        $this->access('PATCH', '/users/'.$alice->getId(), ['add' => ['ventes']]);
        $this->assertStatus(409);
    }

    public function testInvitation(): void
    {
        $this->prepare();
        $created = $this->access('POST', '/users', ['email' => 'Bob@Example.org', 'firstName' => 'Bob', 'groups' => ['atelier']]);
        $this->assertStatus(201);
        self::assertTrue($created['user']['invited']);
        self::assertSame(['atelier'], $created['user']['groups']);
        self::assertFalse($created['user']['admin']);
        $this->access('POST', '/users', ['email' => 'bob@example.org']);
        $this->assertStatus(409);
        $this->access('POST', '/users', ['email' => 'nonsense']);
        $this->assertStatus(422);

        // No sign-in before the password is chosen.
        $this->api('POST', '/api/auth/login', ['email' => 'bob@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(401);

        // A new link replaces the first one.
        $first = $this->token($created['invitation']['url']);
        $token = $this->token($this->access('POST', '/users/'.$created['user']['id'].'/invitation')['url']);
        $this->api('POST', '/api/invitations/check', ['token' => $first]);
        $this->assertStatus(404);
        self::assertSame('bob@example.org', $this->api('POST', '/api/invitations/check', ['token' => $token])['email']);

        $this->api('POST', '/api/invitations/accept', ['token' => $token, 'password' => 'too-short']);
        $this->assertStatus(422);
        $session = $this->api('POST', '/api/invitations/accept', ['token' => $token, 'password' => self::PASSWORD]);
        $this->assertStatus(200);
        self::assertSame('bob@example.org', $this->api('GET', '/api/me', authorization: 'Bearer '.$session['token'])['user']['email']);

        // Once, and never a way to reset the password of an account in use.
        $this->api('POST', '/api/invitations/accept', ['token' => $token, 'password' => self::PASSWORD.'-2']);
        $this->assertStatus(404);
        $this->access('POST', '/users/'.$created['user']['id'].'/invitation');
        $this->assertStatus(409);
        $this->api('POST', '/api/auth/login', ['email' => 'bob@example.org', 'password' => self::PASSWORD]);
        $this->assertStatus(200);
    }

    public function testAnExpiredInvitationIsRefused(): void
    {
        $this->prepare();
        $token = $this->token($this->access('POST', '/users', ['email' => 'bob@example.org'])['invitation']['url']);
        $this->em()->createQuery('UPDATE '.Invitation::class.' i SET i.expiresAt = :past')->execute(['past' => new \DateTimeImmutable('-1 minute')]);

        $this->api('POST', '/api/invitations/accept', ['token' => $token, 'password' => self::PASSWORD]);
        $this->assertStatus(404);
    }

    public function testTheSwitcherOfOnePerson(): void
    {
        $this->prepare();
        $alice = $this->createUser('alice@example.org');
        $bob = $this->createUser('bob@example.org')->setGroups(['atelier']);
        $this->em()->flush();

        self::assertSame(['console'], $this->appsOf((string) $alice->getId()));
        self::assertSame(['console', 'workshop'], $this->appsOf((string) $bob->getId()));
        self::assertSame([], $this->appsOf('someone'));
        $this->request('GET', '/oauth/suite/apps?user='.$bob->getId(), null, 'rocket-workshop', 'not-the-secret');
        $this->assertStatus(401);
    }

    /** @param list<string> $groups */
    private function oauthClient(string $clientId, array $groups = []): OAuthClient
    {
        $client = (new OAuthClient())->setName(ucwords($clientId, '-'))->setClientId($clientId)->setRedirectUris(['https://app.example.org/cb'])
            ->setHomeUrl('https://'.$clientId.'.example.org')->setAllowedGroups($groups);
        $client->useSecret(self::SECRET);
        $this->em()->persist($client);

        return $client;
    }

    /** @return list<string> */
    private function appsOf(string $user): array
    {
        $apps = $this->request('GET', '/oauth/suite/apps?user='.$user, null, 'rocket-workshop', self::SECRET);
        $this->assertStatus(200);

        return array_column($apps['apps'], 'id');
    }

    private function token(string $url): string
    {
        self::assertStringStartsWith('http://localhost:3100/invitation#rai_', $url);

        return (string) parse_url($url, \PHP_URL_FRAGMENT);
    }

    /** @return array<string, mixed> */
    private function access(string $method, string $path = '', ?array $json = null, ?string $actor = null, string $client = 'rocket-console', string $secret = self::SECRET): array
    {
        return $this->request($method, '/oauth/suite/access'.$path, $json, $client, $secret, ['HTTP_X_ROCKET_ACTOR' => $actor ?? (string) $this->admin->getId()]);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $json, string $client, string $secret, array $server = []): array
    {
        $this->client->request($method, $path, server: $server + ['PHP_AUTH_USER' => $client, 'PHP_AUTH_PW' => $secret, 'CONTENT_TYPE' => 'application/json'], content: null === $json ? null : json_encode($json));

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
