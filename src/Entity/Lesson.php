<?php

namespace App\Entity;

use App\Enum\LessonKind;
use App\Enum\ResourceStatus;
use App\Repository\LessonRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LessonRepository::class)]
class Lesson
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CourseSection::class, inversedBy: 'lessons')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CourseSection $section = null;

    #[ORM\Column(length: 255)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 255, enumType: LessonKind::class)]
    private LessonKind $kind = LessonKind::VIDEO;

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column]
    private int $durationSeconds = 0;

    #[ORM\Column]
    private bool $isFreePreview = false;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /**
     * @var Collection<int, CourseResource>
     */
    #[ORM\OneToMany(targetEntity: CourseResource::class, mappedBy: 'lesson', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $resources;

    public function __construct()
    {
        $this->resources = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSection(): ?CourseSection
    {
        return $this->section;
    }

    public function setSection(?CourseSection $section): static
    {
        $this->section = $section;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getKind(): LessonKind
    {
        return $this->kind;
    }

    public function setKind(LessonKind $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getDurationSeconds(): int
    {
        return $this->durationSeconds;
    }

    public function setDurationSeconds(int $durationSeconds): static
    {
        $this->durationSeconds = $durationSeconds;

        return $this;
    }

    public function isFreePreview(): bool
    {
        return $this->isFreePreview;
    }

    public function setIsFreePreview(bool $isFreePreview): static
    {
        $this->isFreePreview = $isFreePreview;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTimeImmutable $deletedAt): static
    {
        $this->deletedAt = $deletedAt;

        return $this;
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    /**
     * @return Collection<int, CourseResource>
     */
    public function getResources(): Collection
    {
        return $this->resources;
    }

    public function getPrimaryResource(): ?CourseResource
    {
        foreach ($this->resources as $resource) {
            if ($resource->getStatus() === ResourceStatus::READY) {
                return $resource;
            }
        }

        $first = $this->resources->first();

        return $first instanceof CourseResource ? $first : null;
    }

    public function addResource(CourseResource $resource): static
    {
        if (!$this->resources->contains($resource)) {
            $this->resources->add($resource);
            $resource->setLesson($this);
        }

        return $this;
    }

    public function removeResource(CourseResource $resource): static
    {
        if ($this->resources->removeElement($resource)) {
            if ($resource->getLesson() === $this) {
                $resource->setLesson(null);
            }
        }

        return $this;
    }
}
