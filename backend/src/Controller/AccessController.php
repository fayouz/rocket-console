<?php

namespace App\Controller;

use App\Access\AccessGrid;
use App\Access\RocketAuthAccess;
use App\Audit\AuditLogger;
use App\Support\Payload;
use Doctrine\ORM\EntityManagerInterface;
use Rocket\Core\Security\ActorContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Who uses which application of the suite, and the invitations. The data stays in Rocket Auth. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/api/access')]
final class AccessController extends AbstractController
{
    public function __construct(
        private readonly AccessGrid $grid,
        private readonly RocketAuthAccess $auth,
        private readonly ActorContext $actor,
        private readonly AuditLogger $audit,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'api_access', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $user = $this->actor->requireUser();
        if (null !== $reason = $this->auth->unavailable($user)) {
            return $this->json(['unavailable' => $reason, 'apps' => [], 'people' => []]);
        }

        return $this->json(['unavailable' => null] + $this->grid->read($user));
    }

    #[Route('/apps/{id}', name: 'api_access_app', methods: ['PATCH'])]
    public function app(string $id, Request $request): JsonResponse
    {
        $restricted = $this->required($request, 'restricted');
        $this->grid->restrict($this->actor->requireUser(), $id, $restricted);

        return $this->done($restricted ? 'access.restrict' : 'access.open', 'app', $id);
    }

    #[Route('/people/{userId}/apps/{id}', name: 'api_access_person', methods: ['PUT'])]
    public function person(string $userId, string $id, Request $request): JsonResponse
    {
        $allowed = $this->required($request, 'allowed');
        $this->grid->grant($this->actor->requireUser(), $userId, $id, $allowed);

        return $this->done($allowed ? 'access.grant' : 'access.revoke', 'user', $userId, ['app' => $id]);
    }

    #[Route('/invitations', name: 'api_access_invite', methods: ['POST'])]
    public function invite(Request $request): JsonResponse
    {
        $p = new Payload($request->toArray());
        $email = (string) $p->string('email', 180, true);
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'Adresse email invalide.');
        }
        $apps = array_values(array_filter($p->array('apps'), is_string(...)));
        $invitation = $this->grid->invite($this->actor->requireUser(), $email, $p->string('firstName', 100), $p->string('lastName', 100), $apps);
        $this->audit->log('access.invite', 'user', $email, null, ['apps' => $apps]);
        $this->em->flush();

        return $this->json($invitation, 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('/people/{userId}/invitation', name: 'api_access_renew_invitation', methods: ['POST'])]
    public function renewInvitation(string $userId): JsonResponse
    {
        $invitation = $this->grid->renewInvitation($this->actor->requireUser(), $userId);
        $this->audit->log('access.renew_invitation', 'user', $userId);
        $this->em->flush();

        return $this->json($invitation, headers: ['Cache-Control' => 'no-store']);
    }

    private function required(Request $request, string $key): bool
    {
        $value = $request->toArray()[$key] ?? null;

        return \is_bool($value) ? $value : throw new HttpException(422, \sprintf('Champ « %s » : vrai ou faux attendu.', $key));
    }

    /** @param array<string, mixed> $data */
    private function done(string $action, string $type, string $id, array $data = []): JsonResponse
    {
        $this->audit->log($action, $type, $id, null, $data);
        $this->em->flush();

        return $this->show();
    }
}
