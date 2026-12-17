<?php

namespace App\Tests\Functional;

use App\Entity\AuditLog;
use App\Tests\ApiTestTrait;
use App\Tests\Support\HttpMock;
use Rocket\Core\Entity\AuthenticationServer;
use Rocket\Core\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The page "Accès": people × applications, on top of the groups of Rocket Auth (a fake one here). */
final class AccessTest extends WebTestCase
{
    use ApiTestTrait;

    private const AUTH = 'http://auth-api';
    private const ENV = ['ROCKET_AUTH_URL' => 'https://auth.example.org', 'ROCKET_AUTH_INTERNAL_URL' => self::AUTH, 'ROCKET_AUTH_CLIENT_SECRET' => 'suite-secret'];
    private const ADMIN = '019b0000-0000-7000-8000-000000000001';
    private const ALICE = '019b0000-0000-7000-8000-000000000002';
    private const LDAP = '019b0000-0000-7000-8000-000000000003';

    /** @var array<string, array<string, mixed>> */
    private array $apps;
    /** @var array<string, array<string, mixed>> */
    private array $users;
    /** @var list<string> */
    private array $headers = [];
    private string $jwt;

    protected function setUp(): void
    {
        $this->env(self::ENV);
        $this->client = static::createClient();
        HttpMock::reset();
        $app = static fn (string $id, array $groups = [], bool $enabled = true) => ['clientId' => $id, 'name' => ucfirst(substr($id, 7)), 'description' => null, 'url' => 'https://'.$id.'.example.org', 'icon' => null, 'enabled' => $enabled, 'allowedGroups' => $groups];
        $user = static fn (string $id, string $email, array $groups = [], bool $editable = true) => ['id' => $id, 'email' => $email, 'name' => $email, 'enabled' => true, 'admin' => false, 'groups' => $groups, 'groupsEditable' => $editable, 'invited' => false];
        $this->apps = ['rocket-console' => $app('rocket-console'), 'rocket-workshop' => $app('rocket-workshop'), 'rocket-place' => $app('rocket-place', ['direction']), 'rocket-old' => $app('rocket-old', [], false)];
        $this->users = [self::ADMIN => $user(self::ADMIN, 'admin@example.org', ['rocket-admins']), self::ALICE => $user(self::ALICE, 'alice@example.org', ['direction']), self::LDAP => $user(self::LDAP, 'ldap@example.org', [], false)];
        HttpMock::on(self::AUTH.'/oauth/suite/access', $this->rocketAuth(...));

        $server = (new AuthenticationServer())->setName('Rocket Auth')->setManaged(true);
        $this->em()->persist($server);
        $admin = $this->createUser('admin@example.org', ['ROLE_ADMIN'])->setAuthenticationServer($server)->setExternalId(self::ADMIN);
        $this->em()->flush();
        $this->jwt = 'Bearer '.$this->jwtFor($admin);
    }

    protected function tearDown(): void
    {
        $this->env(array_fill_keys(array_keys(self::ENV), null));
        parent::tearDown();
    }

    /** @param array<string, string|null> $values */
    private function env(array $values): void
    {
        foreach ($values as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            if (null !== $value) {
                $_SERVER[$name] = $_ENV[$name] = $value;
            }
        }
    }

    /** What Rocket Auth does (see its SuiteAccessController). */
    private function rocketAuth(string $method, string $url, array $options): MockResponse
    {
        $this->headers = $options['headers'];
        $path = explode('/', substr($url, \strlen(self::AUTH.'/oauth/suite/access')));
        $body = json_decode($options['body'] ?? '', true) ?? [];
        $json = static fn (array $data, int $status = 200) => new MockResponse(json_encode($data), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
        if ('GET' === $method) {
            return $json(['apps' => array_values($this->apps), 'users' => array_values($this->users)]);
        }
        if ('apps' === $path[1]) {
            $this->apps[$path[2]]['allowedGroups'] = $body['allowedGroups'];

            return $json($this->apps[$path[2]]);
        }
        $invitation = ['url' => 'https://auth.example.org/invitation#rai_test', 'expiresAt' => '2027-01-01T00:00:00+00:00'];
        if ('POST' === $method && !isset($path[2])) {
            if ('alice@example.org' === $body['email']) {
                return $json(['error' => 'account_exists', 'error_description' => '…'], 409);
            }
            $this->users['new'] = ['id' => 'new', 'email' => $body['email'], 'name' => $body['firstName'], 'enabled' => true, 'admin' => false, 'groups' => $body['groups'], 'groupsEditable' => true, 'invited' => true];

            return $json(['user' => $this->users['new'], 'invitation' => $invitation], 201);
        }
        if ('invitation' === ($path[3] ?? null)) {
            return $json($invitation);
        }
        if (!$this->users[$path[2]]['groupsEditable']) {
            return $json(['error' => 'groups_managed_elsewhere', 'error_description' => '…'], 409);
        }
        $this->users[$path[2]]['groups'] = array_values(array_unique([...array_diff($this->users[$path[2]]['groups'], $body['remove'] ?? []), ...$body['add'] ?? []]));

        return $json($this->users[$path[2]]);
    }

    public function testTheGrid(): void
    {
        $grid = $this->api('GET', '/api/access', authorization: $this->jwt);
        $this->assertStatus(200);
        self::assertContains('Authorization: Basic '.base64_encode('rocket-console:suite-secret'), $this->headers);
        self::assertContains('X-Rocket-Actor: '.self::ADMIN, $this->headers);

        self::assertNull($grid['unavailable']);
        // Disabled applications are left out.
        self::assertSame(['rocket-console' => false, 'rocket-workshop' => false, 'rocket-place' => true], array_column($grid['apps'], 'restricted', 'id'));
        [$admin, $alice] = $grid['people'];
        self::assertTrue($admin['self']);
        self::assertSame(['allowed' => true, 'group' => null], $admin['access']['rocket-workshop']);
        self::assertSame(['allowed' => false, 'group' => null], $admin['access']['rocket-place']);
        self::assertSame(['allowed' => true, 'group' => 'direction'], $alice['access']['rocket-place']);
    }

    public function testRestrictingKeepsTheAccessThenOnePersonLosesIt(): void
    {
        $this->api('PUT', $this->box(self::ALICE, 'rocket-workshop'), ['allowed' => false], $this->jwt);
        $this->assertStatus(409);

        $grid = $this->api('PATCH', '/api/access/apps/rocket-workshop', ['restricted' => true], $this->jwt);
        $this->assertStatus(200);
        self::assertSame(['acces-workshop'], $this->apps['rocket-workshop']['allowedGroups']);
        self::assertSame([true, true, false], array_map(static fn (array $p) => $p['access']['rocket-workshop']['allowed'], $grid['people']));

        $grid = $this->api('PUT', $this->box(self::ALICE, 'rocket-workshop'), ['allowed' => false], $this->jwt);
        $this->assertStatus(200);
        self::assertFalse($grid['people'][1]['access']['rocket-workshop']['allowed']);
        // Her other group is untouched.
        self::assertSame(['direction'], $this->users[self::ALICE]['groups']);

        $this->api('PATCH', '/api/access/apps/rocket-workshop', ['restricted' => false], $this->jwt);
        self::assertSame([], $this->apps['rocket-workshop']['allowedGroups']);
        self::assertSame(['access.restrict', 'access.revoke', 'access.open'], array_map(static fn (AuditLog $log) => $log->toArray()['action'], $this->em()->getRepository(AuditLog::class)->findBy([], ['id' => 'ASC'])));
    }

    public function testGroupsOfRocketAuthAreRespected(): void
    {
        $this->api('PUT', $this->box(self::ALICE, 'rocket-place'), ['allowed' => false], $this->jwt);
        $this->assertStatus(409);
        self::assertStringContainsString('direction', (string) $this->client->getResponse()->getContent());

        $this->api('PUT', $this->box(self::ADMIN, 'rocket-place'), ['allowed' => true], $this->jwt);
        $this->assertStatus(200);
        self::assertSame(['direction', 'acces-place'], $this->apps['rocket-place']['allowedGroups']);
        self::assertSame(['rocket-admins', 'acces-place'], $this->users[self::ADMIN]['groups']);

        $this->api('PUT', $this->box(self::LDAP, 'rocket-place'), ['allowed' => true], $this->jwt);
        $this->assertStatus(409);
    }

    public function testNobodyLocksThemselvesOut(): void
    {
        $this->api('PATCH', '/api/access/apps/rocket-console', ['restricted' => true], $this->jwt);
        $this->api('PUT', $this->box(self::ADMIN, 'rocket-console'), ['allowed' => false], $this->jwt);
        $this->assertStatus(409);
        self::assertContains('acces-console', $this->users[self::ADMIN]['groups']);
    }

    public function testInvitation(): void
    {
        $invitation = $this->api('POST', '/api/access/invitations', ['email' => 'bob@example.org', 'firstName' => 'Bob', 'apps' => ['rocket-place', 'rocket-workshop']], $this->jwt);
        $this->assertStatus(201);
        self::assertSame('https://auth.example.org/invitation#rai_test', $invitation['url']);
        // An open application needs no group, and stays open.
        self::assertSame(['acces-place'], $this->users['new']['groups']);
        self::assertSame([], $this->apps['rocket-workshop']['allowedGroups']);
        self::assertSame([], $this->apps['rocket-console']['allowedGroups']);
        self::assertStringNotContainsString('rai_', json_encode(array_map(static fn (AuditLog $log) => $log->toArray(), $this->em()->getRepository(AuditLog::class)->findAll())));

        $this->api('POST', '/api/access/invitations', ['email' => 'Alice@example.org', 'apps' => ['rocket-place']], $this->jwt);
        $this->assertStatus(409);
        // Refused before any change.
        self::assertSame([], $this->apps['rocket-workshop']['allowedGroups']);
        $this->api('POST', '/api/access/invitations', ['email' => 'carol@example.org', 'apps' => []], $this->jwt);
        $this->assertStatus(422);
        $this->api('POST', '/api/access/invitations', ['email' => 'nonsense', 'apps' => []], $this->jwt);
        $this->assertStatus(422);
        $this->api('POST', '/api/access/people/new/invitation', authorization: $this->jwt);
        $this->assertStatus(200);
    }

    public function testWhoMayNot(): void
    {
        $user = $this->createUser('someone@example.org');
        $this->api('GET', '/api/access', authorization: 'Bearer '.$this->jwtFor($user));
        $this->assertStatus(403);

        // Emergency local administrator: unknown to Rocket Auth.
        $local = 'Bearer '.$this->jwtFor($this->createUser('local@example.org', ['ROLE_ADMIN']));
        self::assertNotNull($this->api('GET', '/api/access', authorization: $local)['unavailable']);
        $this->api('PATCH', '/api/access/apps/rocket-workshop', ['restricted' => true], $local);
        $this->assertStatus(409);

        // Administrator here, not in Rocket Auth; then a Rocket Auth without this API.
        HttpMock::json(self::AUTH.'/oauth/suite/access', ['error' => 'access_denied', 'error_description' => '…'], 403);
        $this->api('GET', '/api/access', authorization: $this->jwt);
        $this->assertStatus(403);
        HttpMock::on(self::AUTH.'/oauth/suite/access', static fn () => new MockResponse('<html>', ['http_code' => 404]));
        $this->api('GET', '/api/access', authorization: $this->jwt);
        $this->assertStatus(502);
        self::assertStringContainsString('mettre à jour', html_entity_decode(json_decode((string) $this->client->getResponse()->getContent(), true)['detail'] ?? ''));
    }

    private function box(string $user, string $app): string
    {
        return '/api/access/people/'.$user.'/apps/'.$app;
    }
}
