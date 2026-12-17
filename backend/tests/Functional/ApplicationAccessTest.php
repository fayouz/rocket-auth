<?php

namespace App\Tests\Functional;

use App\Entity\OAuthClient;
use App\Tests\ApiTestTrait;
use App\Tests\Support\HttpMock;
use Rocket\Core\Entity\User;
use Rocket\Core\Oidc\Jwt;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Who may sign in to which application: the groups allowed on the client. */
final class ApplicationAccessTest extends WebTestCase
{
    use ApiTestTrait {
        setUp as private apiSetUp;
    }

    private const REDIRECT = 'https://crm.example.org/auth/callback';
    private const SECRET = 'a-demo-client-secret-long-enough';

    /** @var list<string> subjects signed out of the application */
    private array $signedOut = [];

    protected function setUp(): void
    {
        $this->apiSetUp();
        HttpMock::reset();
        HttpMock::on('https://crm.example.org/backchannel', function (string $method, string $url, array $options) {
            parse_str((string) $options['body'], $body);
            $this->signedOut[] = Jwt::decode($body['logout_token'])[1]['sub'];

            return new MockResponse('');
        });
    }

    public function testEveryUserWithoutGroups(): void
    {
        $this->oauthClient([]);
        self::assertArrayHasKey('id_token', $this->signIn($this->createUser('alice@example.org')));
    }

    public function testOnlyTheUsersOfTheGroups(): void
    {
        $this->oauthClient(['crm', 'sales']);
        self::assertArrayHasKey('id_token', $this->signIn($this->userIn('alice@example.org', ['sales'])));

        // Administrators included.
        $bob = $this->createUser('bob@example.org', ['ROLE_ADMIN']);
        $check = $this->check($bob);
        self::assertTrue($check['accessDenied']);
        self::assertSame('CRM', $check['client']['name']);
        self::assertStringStartsWith(self::REDIRECT.'?error=access_denied', $check['returnUrl']);

        // The check of the interface cannot be skipped.
        $response = $this->api('POST', '/api/oauth/authorize', ['params' => $this->params(), 'approve' => true], 'Bearer '.$this->jwtFor($bob));
        self::assertStringStartsWith(self::REDIRECT.'?error=access_denied', $response['redirectUrl']);

        // prompt=none: straight back to the application.
        self::assertStringContainsString('error=access_denied', $this->check($bob, ['prompt' => 'none'])['redirectUrl']);
    }

    public function testLosingTheGroupEndsTheSignIn(): void
    {
        $this->oauthClient(['crm']);
        $alice = $this->userIn('alice@example.org', ['crm', 'sales']);
        $tokens = $this->signIn($alice);
        $admin = 'Bearer '.$this->jwtFor($this->createUser('admin@example.org', ['ROLE_ADMIN']));

        // Another group: nothing changes.
        $this->api('PATCH', '/api/users/'.$alice->getId(), ['groups' => ['crm']], $admin);
        $this->assertStatus(200);
        self::assertSame([], $this->signedOut);

        $this->api('PATCH', '/api/users/'.$alice->getId(), ['groups' => ['sales']], $admin);
        $this->assertStatus(200);
        self::assertSame([(string) $alice->getId()], $this->signedOut);
        self::assertSame('invalid_grant', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])['error']);
    }

    public function testRestrictingTheApplicationSignsTheOthersOut(): void
    {
        $client = $this->oauthClient([]);
        $alice = $this->userIn('alice@example.org', ['crm']);
        $bob = $this->createUser('bob@example.org');
        $aliceTokens = $this->signIn($alice);
        $bobTokens = $this->signIn($bob);

        $admin = 'Bearer '.$this->jwtFor($this->createUser('admin@example.org', ['ROLE_ADMIN']));
        $updated = $this->api('PATCH', '/api/oauth/clients/'.$client->getId(), ['allowedGroups' => ['crm', ' crm ']], $admin);
        $this->assertStatus(200);
        self::assertSame(['crm'], $updated['allowedGroups']);

        self::assertSame([(string) $bob->getId()], $this->signedOut);
        self::assertArrayHasKey('id_token', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $aliceTokens['refresh_token']]));
        self::assertSame('invalid_grant', $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $bobTokens['refresh_token']])['error']);
    }

    public function testANewApplicationIsRestrictedToItsCreator(): void
    {
        $admin = $this->createUser('admin@example.org', ['ROLE_ADMIN']);
        $jwt = 'Bearer '.$this->jwtFor($admin);
        $create = function (array $body) use ($jwt): array {
            $client = $this->api('POST', '/api/oauth/clients', $body + ['redirectUris' => [self::REDIRECT]], $jwt);
            $this->assertStatus(201);

            return $client;
        };

        self::assertSame(['acces-print'], $create(['name' => 'Print', 'clientId' => 'rocket-print'])['allowedGroups']);
        self::assertSame([], $create(['name' => 'Wiki', 'clientId' => 'wiki', 'openToEveryone' => true])['allowedGroups']);
        self::assertSame(['ventes'], $create(['name' => 'CRM', 'clientId' => 'crm', 'allowedGroups' => ['ventes']])['allowedGroups']);
        self::assertSame([], $create(['name' => 'Robot', 'clientId' => 'robot', 'grantTypes' => ['client_credentials']])['allowedGroups']);

        // Only the group of the first one, and only for the creator.
        $this->em()->clear();
        $print = $this->em()->getRepository(OAuthClient::class)->findOneBy(['clientId' => 'rocket-print']);
        $creator = $this->em()->find(User::class, $admin->getId());
        self::assertSame(['acces-print'], $creator->getGroups());
        self::assertTrue($print->allowsUser($creator));
        self::assertFalse($print->allowsUser($this->createUser('bob@example.org')));

        // Emptying the list later opens the application: that is a choice.
        self::assertSame([], $this->api('PATCH', '/api/oauth/clients/'.$print->getId(), ['allowedGroups' => []], $jwt)['allowedGroups']);
    }

    public function testACodeIsRefusedWhenTheAccessWasLostMeanwhile(): void
    {
        $this->oauthClient(['crm']);
        $alice = $this->userIn('alice@example.org', ['crm']);
        $code = $this->code($alice);
        $user = $this->em()->find(User::class, $alice->getId());
        $user->setGroups([]);
        $this->em()->flush();

        self::assertSame('invalid_grant', $this->exchange($code)['error']);
    }

    /** @param list<string> $groups */
    private function oauthClient(array $groups): OAuthClient
    {
        $client = (new OAuthClient())->setName('CRM')->setClientId('crm')->setRedirectUris([self::REDIRECT])->setTrusted(true)
            ->setAllowedGroups($groups)->setBackchannelLogoutUri('https://crm.example.org/backchannel');
        $client->useSecret(self::SECRET);
        $this->em()->persist($client);
        $this->em()->flush();

        return $client;
    }

    /** @param list<string> $groups */
    private function userIn(string $email, array $groups): User
    {
        $user = $this->createUser($email)->setGroups($groups);
        $this->em()->flush();

        return $user;
    }

    /** @return array<string, string> */
    private function params(array $overrides = []): array
    {
        return $overrides + ['response_type' => 'code', 'client_id' => 'crm', 'redirect_uri' => self::REDIRECT, 'scope' => 'openid email'];
    }

    /** @return array<string, mixed> */
    private function check(User $user, array $params = []): array
    {
        return $this->api('GET', '/api/oauth/authorize?'.http_build_query($this->params($params)), authorization: 'Bearer '.$this->jwtFor($user));
    }

    private function code(User $user): string
    {
        $response = $this->api('POST', '/api/oauth/authorize', ['params' => $this->params(), 'approve' => true], 'Bearer '.$this->jwtFor($user));
        parse_str((string) parse_url($response['redirectUrl'], \PHP_URL_QUERY), $query);

        return $query['code'];
    }

    /** @return array<string, mixed> */
    private function signIn(User $user): array
    {
        return $this->exchange($this->code($user));
    }

    /** @return array<string, mixed> */
    private function exchange(string $code): array
    {
        return $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT]);
    }

    /** @return array<string, mixed> */
    private function token(array $body): array
    {
        $this->client->request('POST', '/oauth/token', $body, server: ['PHP_AUTH_USER' => 'crm', 'PHP_AUTH_PW' => self::SECRET]);

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
