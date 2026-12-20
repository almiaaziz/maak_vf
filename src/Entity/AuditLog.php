<?php

namespace App\Entity;

use App\Repository\AuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AuditLogRepository::class)]
#[ORM\Index(name: 'IDX_AUDIT_LOG_ACTION', columns: ['action'])]
#[ORM\Index(name: 'IDX_AUDIT_LOG_ENTITY', columns: ['entity_type', 'entity_id'])]
#[ORM\Index(name: 'IDX_AUDIT_LOG_CREATED_AT', columns: ['created_at'])]
class AuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $actor = null;

    #[ORM\Column(length: 100)]
    private string $actorRole = 'SYSTEM';

    #[ORM\Column(length: 100)]
    private string $action = '';

    #[ORM\Column(length: 100)]
    private string $entityType = '';

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $entityId = null;

    /**
     * @var ?array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $beforeData = null;

    /**
     * @var ?array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $afterData = null;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ip = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $userAgent = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $requestId = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * @param ?array<string, mixed> $beforeData
     * @param ?array<string, mixed> $afterData
     */
    public static function record(
        ?User $actor,
        string $actorRole,
        string $action,
        string $entityType,
        int|string|null $entityId = null,
        ?array $beforeData = null,
        ?array $afterData = null,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $requestId = null,
    ): self {
        $log = new self();
        $log->actor = $actor;
        $log->actorRole = $actorRole;
        $log->action = $action;
        $log->entityType = $entityType;
        $log->entityId = $entityId !== null ? (string) $entityId : null;
        $log->beforeData = $beforeData;
        $log->afterData = $afterData;
        $log->ip = $ip;
        $log->userAgent = $userAgent;
        $log->requestId = $requestId;

        return $log;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getActor(): ?User
    {
        return $this->actor;
    }

    public function getActorRole(): string
    {
        return $this->actorRole;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    public function getEntityId(): ?string
    {
        return $this->entityId;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function getBeforeData(): ?array
    {
        return $this->beforeData;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function getAfterData(): ?array
    {
        return $this->afterData;
    }

    public function getIp(): ?string
    {
        return $this->ip;
    }

    public function getUserAgent(): ?string
    {
        return $this->userAgent;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
