<?php

namespace App\Tests\Functional;

use App\Tests\ApiTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Outside the debug mode, as in production, people still read our messages. */
final class ErrorMessageTest extends WebTestCase
{
    use ApiTestTrait;

    protected function setUp(): void
    {
        $this->client = static::createClient(['debug' => false]);
    }

    public function testTheMessageIsKept(): void
    {
        $admin = 'Bearer '.$this->jwtFor($this->createUser('admin@example.org', ['ROLE_ADMIN']));
        self::assertSame('La Console n’est pas reliée à Rocket Auth.', $this->api('PATCH', '/api/access/apps/rocket-host', ['restricted' => true], $admin)['detail']);
        $this->assertStatus(409);
    }
}
