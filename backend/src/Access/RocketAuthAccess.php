<?php

namespace App\Access;

use Rocket\Core\Entity\User;
use Rocket\Core\Suite\SuiteSettings;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The access API of Rocket Auth (/oauth/suite/access), called as this application for the signed-in administrator.
 * Rocket Auth decides: it refuses anyone who is not one of its administrators.
 */
final class RocketAuthAccess
{
    private const MESSAGES = [
        'invalid_client' => 'Rocket Auth ne reconnaît pas la Console : vérifier son client ID et son secret.',
        'account_exists' => 'Un compte utilise déjà cette adresse email.',
        'groups_managed_elsewhere' => 'Les groupes de ce compte viennent de l’annuaire : les changer dans l’annuaire.',
        'invitation_not_allowed' => 'Cette personne a déjà activé son compte.',
        'not_found' => 'Introuvable dans Rocket Auth. Recharger la page.',
        'invalid_request' => 'Rocket Auth a refusé ces informations : vérifier l’adresse email.',
        'access_denied' => 'Il faut être administrateur de Rocket Auth, et que l’option « Peut gérer les accès » soit activée sur le client de la Console.',
    ];

    public function __construct(private readonly SuiteSettings $suite, private readonly HttpClientInterface $http)
    {
    }

    /** Why the access cannot be managed from here; null when it can be tried. */
    public function unavailable(User $user): ?string
    {
        return match (true) {
            !$this->suite->isSuite() => 'La Console n’est pas reliée à Rocket Auth.',
            null === $this->subject($user) => 'Cette session utilise un mot de passe local. Se connecter avec Rocket Auth pour gérer les accès.',
            default => null,
        };
    }

    public function subject(User $user): ?string
    {
        return $user->getAuthenticationServer()?->isManaged() ? $user->getExternalId() : null;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    public function call(User $actor, string $method, string $path = '', ?array $body = null): array
    {
        if (null !== $reason = $this->unavailable($actor)) {
            throw new HttpException(409, $reason);
        }
        $base = '' !== $this->suite->authInternalUrl() ? $this->suite->authInternalUrl() : $this->suite->authUrl();
        try {
            $response = $this->http->request($method, $base.'/oauth/suite/access'.$path, [
                'auth_basic' => [rawurlencode($this->suite->clientId()), rawurlencode($this->suite->clientSecret())],
                'headers' => ['Accept' => 'application/json', 'X-Rocket-Actor' => (string) $this->subject($actor)],
                'timeout' => 10,
            ] + (null === $body ? [] : ['json' => $body]));
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            // A 404 without JSON: a version of Rocket Auth without this API.
            throw new HttpException(502, 404 === ($status ?? null) ? 'Cette version de Rocket Auth ne permet pas de gérer les accès : la mettre à jour.' : 'Rocket Auth ne répond pas. Réessayer dans un instant.', $e);
        }
        if ($status >= 400) {
            $error = \is_string($data['error'] ?? null) ? $data['error'] : '';
            if (404 === $status && 'not_found' !== $error) {
                throw new HttpException(502, 'Cette version de Rocket Auth ne permet pas de gérer les accès : la mettre à jour.');
            }
            // A 401 would sign the person out of the Console.
            throw new HttpException(401 === $status ? 502 : $status, self::MESSAGES[$error] ?? 'Rocket Auth a refusé la demande.');
        }

        return $data;
    }
}
