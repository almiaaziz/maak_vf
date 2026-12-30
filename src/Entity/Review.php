<?php

namespace App\Entity;

use App\Enum\ReviewStatus;
use App\Repository\ReviewRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ReviewRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_REVIEW_PARENT_COURSE', fields: ['parent', 'course'])]
class Review
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Course::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Course $course = null;

    #[ORM\ManyToOne(targetEntity: ParentProfile::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ParentProfile $parent = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $rating = 5;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comment = null;

    #[ORM\Column(length: 255, enumType: ReviewStatus::class)]
    private ReviewStatus $status = ReviewStatus::PENDING;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $moderatedAt = null;

    public function __construct(Course $course, ParentProfile $parent, int $rating, ?string $comment)
    {
        $this->course = $course;
        $this->parent = $parent;
        $this->rating = max(1, min(5, $rating));
        $this->comment = $comment !== null && trim($comment) !== '' ? trim($comment) : null;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCourse(): ?Course
    {
        return $this->course;
    }

    public function getParent(): ?ParentProfile
    {
        return $this->parent;
    }

    public function getRating(): int
    {
        return $this->rating;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function getStatus(): ReviewStatus
    {
        return $this->status;
    }

    public function approve(): static
    {
        $this->status = ReviewStatus::APPROVED;
        $this->moderatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function reject(): static
    {
        $this->status = ReviewStatus::REJECTED;
        $this->moderatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getModeratedAt(): ?\DateTimeImmutable
    {
        return $this->moderatedAt;
    }
}