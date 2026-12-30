<?php

namespace App\Entity;

use App\Repository\EnrollmentRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EnrollmentRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_ENROLLMENT_PARENT_COURSE', fields: ['parent', 'course'])]
class Enrollment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ParentProfile::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ParentProfile $parent = null;

    #[ORM\ManyToOne(targetEntity: Course::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ?Course $course = null;

    #[ORM\ManyToOne(targetEntity: Order::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ?Order $sourceOrder = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    // Phase 4 will add the link to Student here.

    public function __construct(ParentProfile $parent, Course $course, Order $order)
    {
        $this->parent = $parent;
        $this->course = $course;
        $this->sourceOrder = $order;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getParent(): ?ParentProfile
    {
        return $this->parent;
    }

    public function getCourse(): ?Course
    {
        return $this->course;
    }

    public function getOrder(): ?Order
    {
        return $this->sourceOrder;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}