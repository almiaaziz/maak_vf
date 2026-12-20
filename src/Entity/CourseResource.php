<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ResourceKind;
use App\Enum\ResourceStatus;
use App\Repository\CourseResourceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseResourceRepository::class)]
#[ORM\Index(name: 'idx_course_resource_lesson', columns: ['lesson_id'])]
class CourseResource
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Lesson::class, inversedBy: 'resources')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Lesson $lesson = null;

    #[ORM\Column(length: 255, enumType: ResourceKind::class)]
    private ResourceKind $kind = ResourceKind::DOCUMENT;

    #[ORM\Column(length: 255)]
    private string $originalFilename = '';

    #[ORM\Column(length: 255)]
    private string $storageKey = '';

    #[ORM\Column(length: 255)]
    private string $mimeType = 'application/octet-stream';

    #[ORM\Column(type: Types::BIGINT)]
    private int $sizeBytes = 0;

    #[ORM\Column(length: 255, enumType: ResourceStatus::class)]
    private ResourceStatus $status = ResourceStatus::UPLOADING;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLesson(): ?Lesson
    {
        return $this->lesson;
    }

    public function setLesson(?Lesson $lesson): static
    {
        $this->lesson = $lesson;

        return $this;
    }

    public function getKind(): ResourceKind
    {
        return $this->kind;
    }

    public function setKind(ResourceKind $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function getOriginalFilename(): string
    {
        return $this->originalFilename;
    }

    public function setOriginalFilename(string $originalFilename): static
    {
        $this->originalFilename = $originalFilename;

        return $this;
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function setStorageKey(string $storageKey): static
    {
        $this->storageKey = $storageKey;

        return $this;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function setMimeType(string $mimeType): static
    {
        $this->mimeType = $mimeType;

        return $this;
    }

    public function getSizeBytes(): int
    {
        return $this->sizeBytes;
    }

    public function setSizeBytes(int $sizeBytes): static
    {
        $this->sizeBytes = max(0, $sizeBytes);

        return $this;
    }

    public function getStatus(): ResourceStatus
    {
        return $this->status;
    }

    public function setStatus(ResourceStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function isReady(): bool
    {
        return $this->status === ResourceStatus::READY;
    }

    public function isVideo(): bool
    {
        return $this->kind === ResourceKind::VIDEO || str_starts_with($this->mimeType, 'video/');
    }

    public function isPdf(): bool
    {
        return $this->kind === ResourceKind::PDF || $this->mimeType === 'application/pdf';
    }

    public function getFormattedSize(): string
    {
        if ($this->sizeBytes >= 1048576) {
            return sprintf('%.1f MB', $this->sizeBytes / 1048576);
        }

        if ($this->sizeBytes >= 1024) {
            return sprintf('%.0f KB', $this->sizeBytes / 1024);
        }

        return sprintf('%d B', $this->sizeBytes);
    }
}
