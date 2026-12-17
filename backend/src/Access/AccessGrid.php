<?php

namespace App\Access;

use Rocket\Core\Entity\User;
use Rocket\Core\Suite\SuiteSettings;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * People × applications. Rocket Auth only knows groups: each restricted application gets its own group here
 * ("acces-workshop"), so that ticking a box never changes the access to anything else. The other groups allowed on an
 * application (set in Rocket Auth) are respected, and never changed.
 */
final class AccessGrid
{
    public function __construct(private readonly RocketAuthAccess $auth, private readonly SuiteSettings $suite)
    {
    }

    /** @return array{apps: list<array<string, mixed>>, people: list<array<string, mixed>>} */
    public function read(User $actor): array
    {
        $data = $this->auth->call($actor, 'GET');
        $apps = array_values(array_filter($data['apps'], static fn (array $app) => $app['enabled']));

        return [
            'apps' => array_map(static fn (array $app) => [
                'id' => $app['clientId'],
                'name' => $app['name'],
                'icon' => $app['icon'],
                'url' => $app['url'],
                'restricted' => [] !== $app['allowedGroups'],
            ], $apps),
            'people' => array_map(fn (array $user) => [
                'id' => $user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
                'enabled' => $user['enabled'],
                'admin' => $user['admin'],
                'invited' => $user['invited'],
                'self' => $user['id'] === $this->auth->subject($actor),
                'editable' => $user['groupsEditable'],
                'access' => array_combine(array_column($apps, 'clientId'), array_map(static fn (array $app) => self::access($user, $app), $apps)),
            ], $data['users']),
        ];
    }

    /**
     * Restricts an application, or opens it to everyone. Restricting takes nothing away: whoever could sign in keeps
     * the access, to be removed person by person.
     */
    public function restrict(User $actor, string $appId, bool $restricted): void
    {
        $data = $this->auth->call($actor, 'GET');
        $app = $this->app($data, $appId);
        if ($restricted === ([] !== $app['allowedGroups'])) {
            return;
        }
        if ($restricted) {
            $group = self::group($appId);
            foreach ($data['users'] as $user) {
                if ($user['groupsEditable'] && !\in_array($group, $user['groups'], true)) {
                    $this->auth->call($actor, 'PATCH', '/users/'.rawurlencode($user['id']), ['add' => [$group]]);
                }
            }
        }
        $this->auth->call($actor, 'PATCH', '/apps/'.rawurlencode($appId), ['allowedGroups' => $restricted ? [self::group($appId)] : []]);
    }

    public function grant(User $actor, string $userId, string $appId, bool $allowed): void
    {
        $data = $this->auth->call($actor, 'GET');
        $app = $this->app($data, $appId);
        $user = array_column($data['users'], null, 'id')[$userId] ?? throw new HttpException(404, 'Personne introuvable. Recharger la page.');
        if ([] === $app['allowedGroups']) {
            throw new HttpException(409, \sprintf('%s est ouverte à tout le monde : la réserver d’abord à certaines personnes.', $app['name']));
        }
        $access = self::access($user, $app);
        if (!$allowed && null !== $access['group']) {
            throw new HttpException(409, \sprintf('Cet accès vient du groupe « %s » : le retirer dans Rocket Auth.', $access['group']));
        }
        if (!$allowed && $appId === $this->suite->clientId() && $userId === $this->auth->subject($actor)) {
            throw new HttpException(409, 'Impossible de retirer son propre accès à la Console.');
        }
        $group = self::group($appId);
        if ($allowed) {
            $this->ensureGroup($actor, $app);
        }
        $this->auth->call($actor, 'PATCH', '/users/'.rawurlencode($userId), [$allowed ? 'add' : 'remove' => [$group]]);
    }

    /**
     * The person gets these applications. The ones open to everyone stay open, to this person too: the page offers to
     * restrict them before inviting.
     *
     * @param list<string> $appIds
     *
     * @return array{url: string, expiresAt: string}
     */
    public function invite(User $actor, string $email, ?string $firstName, ?string $lastName, array $appIds): array
    {
        if ([] === $appIds) {
            throw new HttpException(422, 'Choisir au moins une application.');
        }
        $data = $this->auth->call($actor, 'GET');
        $chosen = array_map(fn (string $appId) => $this->app($data, $appId), $appIds);
        // Before any change: Rocket Auth would refuse the account at the very end.
        if (\in_array(mb_strtolower($email), array_map(mb_strtolower(...), array_column($data['users'], 'email')), true)) {
            throw new HttpException(409, 'Un compte utilise déjà cette adresse email : choisir ses accès dans le tableau.');
        }

        $groups = [];
        foreach ($chosen as $app) {
            if ([] !== $app['allowedGroups']) {
                $this->ensureGroup($actor, $app);
                $groups[] = self::group($app['clientId']);
            }
        }

        return $this->auth->call($actor, 'POST', '/users', ['email' => $email, 'firstName' => $firstName, 'lastName' => $lastName, 'groups' => $groups])['invitation'];
    }

    /** @return array{url: string, expiresAt: string} */
    public function renewInvitation(User $actor, string $userId): array
    {
        return $this->auth->call($actor, 'POST', '/users/'.rawurlencode($userId).'/invitation');
    }

    private static function group(string $appId): string
    {
        return 'acces-'.preg_replace('/^rocket-/', '', $appId);
    }

    /** An application restricted in Rocket Auth to other groups: the group of the Console is added to them. */
    private function ensureGroup(User $actor, array $app): void
    {
        $group = self::group($app['clientId']);
        if (!\in_array($group, $app['allowedGroups'], true)) {
            $this->auth->call($actor, 'PATCH', '/apps/'.rawurlencode($app['clientId']), ['allowedGroups' => [...$app['allowedGroups'], $group]]);
        }
    }

    /** @return array<string, mixed> */
    private function app(array $data, string $appId): array
    {
        return array_column($data['apps'], null, 'clientId')[$appId] ?? throw new HttpException(404, 'Application introuvable. Recharger la page.');
    }

    /** @return array{allowed: bool, group: string|null} group: the access comes from this group, not from the box */
    private static function access(array $user, array $app): array
    {
        if ([] === $app['allowedGroups']) {
            return ['allowed' => true, 'group' => null];
        }
        $others = array_values(array_diff(array_intersect($app['allowedGroups'], $user['groups']), [self::group($app['clientId'])]));

        return [
            'allowed' => [] !== array_intersect($app['allowedGroups'], $user['groups']),
            'group' => $others[0] ?? null,
        ];
    }
}
