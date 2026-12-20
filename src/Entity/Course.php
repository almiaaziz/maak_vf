<?php

namespace App\Entity;

use App\Enum\CourseStatus;
use App\Repository\CourseRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CourseRepository::class)]
class Course
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: TeacherProfile::class, inversedBy: 'courses')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?TeacherProfile $teacher = null;

    #[ORM\ManyToOne(targetEntity: Subject::class, inversedBy: 'courses')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Subject $subject = null;

    #[ORM\Column(length: 255)]
    private ?string $title = null;

    #[ORM\Column(length: 255)]
    private ?string $shortDescription = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 255)]
    private ?string $language = null;

    #[ORM\Column]
    private ?int $priceMinor = 0;

    #[ORM\Column(length: 10)]
    private ?string $currency = 'TND';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $thumbnailKey = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $learningObjectives = [];

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $prerequisites = [];

    #[ORM\Column(length: 255, enumType: CourseStatus::class)]
    private CourseStatus $status = CourseStatus::DRAFT;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column]
    private int $totalDurationSeconds = 0;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    /**
     * @var Collection<int, SchoolLevel>
     */
    #[ORM\ManyToMany(targetEntity: SchoolLevel::class, inversedBy: 'courses')]
    #[ORM\JoinTable(name: 'course_school_level')]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $levels;

    /**
     * @var Collection<int, CourseSection>
     */
    #[ORM\OneToMany(targetEntity: CourseSection::class, mappedBy: 'course', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $sections;

    /**
     * @var Collection<int, CourseModerationEvent>
     */
    #[ORM\OneToMany(targetEntity: CourseModerationEvent::class, mappedBy: 'course', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $moderationHistory;

    public function __construct()
    {
        $this->levels = new ArrayCollection();
        $this->sections = new ArrayCollection();
        $this->moderationHistory = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTeacher(): ?TeacherProfile
    {
        return $this->teacher;
    }

    public function setTeacher(?TeacherProfile $teacher): static
    {
        $this->teacher = $teacher;

        return $this;
    }

    public function getSubject(): ?Subject
    {
        return $this->subject;
    }

    public function setSubject(?Subject $subject): static
    {
        $this->subject = $subject;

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

    public function getShortDescription(): ?string
    {
        return $this->shortDescription;
    }

    public function setShortDescription(string $shortDescription): static
    {
        $this->shortDescription = $shortDescription;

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

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(string $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function getPriceMinor(): ?int
    {
        return $this->priceMinor;
    }

    public function setPriceMinor(?int $priceMinor): static
    {
        $this->priceMinor = $priceMinor;

        return $this;
    }

    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getThumbnailKey(): ?string
    {
        return $this->thumbnailKey;
    }

    public function setThumbnailKey(?string $thumbnailKey): static
    {
        $this->thumbnailKey = $thumbnailKey;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getLearningObjectives(): array
    {
        return $this->learningObjectives;
    }

    /**
     * @param list<string> $learningObjectives
     */
    public function setLearningObjectives(array $learningObjectives): static
    {
        $this->learningObjectives = array_values($learningObjectives);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getPrerequisites(): array
    {
        return $this->prerequisites;
    }

    /**
     * @param list<string> $prerequisites
     */
    public function setPrerequisites(array $prerequisites): static
    {
        $this->prerequisites = array_values($prerequisites);

        return $this;
    }

    public function getStatus(): CourseStatus
    {
        return $this->status;
    }

    public function setStatus(CourseStatus|string $status): static
    {
        $this->status = is_string($status) ? CourseStatus::from($status) : $status;

        return $this;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function setPublishedAt(?\DateTimeImmutable $publishedAt): static
    {
        $this->publishedAt = $publishedAt;

        return $this;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function setSubmittedAt(?\DateTimeImmutable $submittedAt): static
    {
        $this->submittedAt = $submittedAt;

        return $this;
    }

    public function getTotalDurationSeconds(): int
    {
        return $this->totalDurationSeconds;
    }

    public function setTotalDurationSeconds(int $totalDurationSeconds): static
    {
        $this->totalDurationSeconds = $totalDurationSeconds;

        return $this;
    }

    public function calculateDuration(): int
    {
        $total = 0;
        foreach ($this->sections as $section) {
            if ($section->isDeleted()) {
                continue;
            }
            foreach ($section->getLessons() as $lesson) {
                if (!$lesson->isDeleted()) {
                    $total += $lesson->getDurationSeconds();
                }
            }
        }
        $this->totalDurationSeconds = $total;

        return $total;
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
     * @return Collection<int, SchoolLevel>
     */
    public function getLevels(): Collection
    {
        return $this->levels;
    }

    public function addLevel(SchoolLevel $level): static
    {
        if (!$this->levels->contains($level)) {
            $this->levels->add($level);
        }

        return $this;
    }

    public function removeLevel(SchoolLevel $level): static
    {
        $this->levels->removeElement($level);

        return $this;
    }

    /**
     * @return Collection<int, CourseSection>
     */
    public function getSections(): Collection
    {
        return $this->sections;
    }

    public function addSection(CourseSection $section): static
    {
        if (!$this->sections->contains($section)) {
            $this->sections->add($section);
            $section->setCourse($this);
        }

        return $this;
    }

    public function removeSection(CourseSection $section): static
    {
        if ($this->sections->removeElement($section)) {
            if ($section->getCourse() === $this) {
                $section->setCourse(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, CourseModerationEvent>
     */
    public function getModerationHistory(): Collection
    {
        return $this->moderationHistory;
    }

    public function addModerationEvent(CourseModerationEvent $event): static
    {
        if (!$this->moderationHistory->contains($event)) {
            $this->moderationHistory->add($event);
            $event->setCourse($this);
        }

        return $this;
    }
}
