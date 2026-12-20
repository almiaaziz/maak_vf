<?php

namespace App\Entity;

use App\Enum\CourseStatus;
use App\Repository\CourseModerationEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseModerationEventRepository::class)]
class CourseModerationEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Course::class, inversedBy: 'moderationHistory')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Course $course = null;

    #[ORM\ManyToOne(targetEntity: AdminProfile::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AdminProfile $admin = null;

    #[ORM\Column(length: 255, enumType: CourseStatus::class)]
    private CourseStatus $fromStatus = CourseStatus::DRAFT;

    #[ORM\Column(length: 255, enumType: CourseStatus::class)]
    private CourseStatus $toStatus = CourseStatus::PENDING_REVIEW;

    #[ORM\Column(length: 255)]
    private string $action = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reason = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function recordEvent(
        Course $course,
        CourseStatus $fromStatus,
        CourseStatus $toStatus,
        string $action,
        ?string $reason = null,
        ?AdminProfile $admin = null,
        ?\DateTimeImmutable $createdAt = null,
    ): self {
        $event = (new self())
            ->setCourse($course)
            ->setAdmin($admin)
            ->setFromStatus($fromStatus)
            ->setToStatus($toStatus)
            ->setAction($action)
            ->setReason($reason !== null && trim($reason) !== '' ? trim($reason) : null);

        if ($createdAt !== null) {
            $event->setCreatedAt($createdAt);
        }

        $course->addModerationEvent($event);

        return $event;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCourse(): ?Course
    {
        return $this->course;
    }

    public function setCourse(?Course $course): static
    {
        $this->course = $course;

        return $this;
    }

    public function getAdmin(): ?AdminProfile
    {
        return $this->admin;
    }

    public function setAdmin(?AdminProfile $admin): static
    {
        $this->admin = $admin;

        return $this;
    }

    public function getFromStatus(): CourseStatus
    {
        return $this->fromStatus;
    }

    public function setFromStatus(CourseStatus|string $fromStatus): static
    {
        $this->fromStatus = is_string($fromStatus) ? CourseStatus::from($fromStatus) : $fromStatus;

        return $this;
    }

    public function getToStatus(): CourseStatus
    {
        return $this->toStatus;
    }

    public function setToStatus(CourseStatus|string $toStatus): static
    {
        $this->toStatus = is_string($toStatus) ? CourseStatus::from($toStatus) : $toStatus;

        return $this;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function setAction(string $action): static
    {
        $this->action = $action;

        return $this;
    }

    public function getActionLabel(): string
    {
        return match ($this->action) {
            'submit_for_review' => 'Submitted for review',
            'resubmit_for_review' => 'Resubmitted for review',
            'approve' => 'Approved',
            'request_changes' => 'Changes requested',
            'reject' => 'Rejected',
            'publish' => 'Published',
            'unpublish' => 'Unpublished',
            'suspend' => 'Suspended',
            'restore' => 'Restored',
            'archive' => 'Archived',
            default => ucfirst(str_replace('_', ' ', $this->action)),
        };
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setReason(?string $reason): static
    {
        $this->reason = $reason;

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
}
