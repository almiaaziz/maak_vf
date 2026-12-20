<?php

namespace App\Service;

use App\Entity\AuditLog;
use App\Entity\User;
use App\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class AuditLogger
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private RequestStack $requestStack,
    ) {}

    /**
     * @param ?array<string, mixed> $before
     * @param ?array<string, mixed> $after
     */
    public function log(
        string $action,
        string $entityType,
        int|string|null $entityId = null,
        ?array $before = null,
        ?array $after = null,
        ?User $actor = null,
        bool $flush = true,
    ): AuditLog {
        $resolvedActor = $actor;
        if (!$resolvedActor instanceof User) {
            $securityUser = $this->security->getUser();
            if ($securityUser instanceof User) {
                $resolvedActor = $securityUser;
            }
        }

        $actorRole = $this->resolveActorRole($resolvedActor);
        $request = $this->requestStack->getCurrentRequest();

        $ip = $request?->getClientIp();
        $userAgent = null;
        $requestId = null;

        if ($request instanceof Request) {
            $rawUa = trim((string) $request->headers->get('User-Agent', ''));
            $userAgent = $rawUa !== '' ? substr($rawUa, 0, 512) : null;
            $requestId = $this->resolveRequestId($request);
        }

        $log = AuditLog::record(
            actor: $resolvedActor,
            actorRole: $actorRole,
            action: strtoupper(trim($action)),
            entityType: trim($entityType),
            entityId: $entityId,
            beforeData: $before,
            afterData: $after,
            ip: $ip,
            userAgent: $userAgent,
            requestId: $requestId,
        );

        $this->entityManager->persist($log);
        if ($flush) {
            $this->entityManager->flush();
        }

        return $log;
    }

    private function resolveActorRole(?User $actor): string
    {
        if (!$actor instanceof User) {
            return 'SYSTEM';
        }

        $roles = $actor->getRoles();
        foreach ([UserRole::ROLE_ADMIN->value, UserRole::ROLE_TEACHER->value, UserRole::ROLE_PARENT->value] as $candidate) {
            if (in_array($candidate, $roles, true)) {
                return $candidate;
            }
        }

        return $roles[0] ?? 'ROLE_USER';
    }

    private function resolveRequestId(Request $request): string
    {
        $headerId = trim((string) $request->headers->get('X-Request-Id', ''));
        if ($headerId !== '') {
            return substr($headerId, 0, 64);
        }

        $existing = $request->attributes->get('_maak_request_id');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $generated = bin2hex(random_bytes(8));
        $request->attributes->set('_maak_request_id', $generated);

        return $generated;
    }
}
