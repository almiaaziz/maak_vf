<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\CourseSection;
use App\Entity\Lesson;
use App\Enum\LessonKind;
use App\Repository\CourseSectionRepository;
use App\Repository\LessonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class CurriculumManager
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CourseSectionRepository $sections,
        private LessonRepository $lessons,
    ) {}

    /**
     * @return list<array{section: CourseSection, lessons: list<Lesson>}>
     */
    public function getCurriculumTree(Course $course): array
    {
        $tree = [];
        foreach ($this->sections->findActiveByCourse($course) as $section) {
            $tree[] = [
                'section' => $section,
                'lessons' => $this->lessons->findActiveBySection($section),
            ];
        }

        return $tree;
    }

    public function addSection(Course $course, string $title): CourseSection
    {
        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            throw new \InvalidArgumentException('Section title cannot be empty.');
        }

        $now = new \DateTimeImmutable();
        $activeSections = $this->sections->findActiveByCourse($course);

        $section = new CourseSection();
        $section->setTitle($cleanTitle);
        $section->setCreatedAt($now);
        $course->addSection($section);
        $this->entityManager->persist($section);

        $activeSections[] = $section;
        $this->reindexSections($activeSections, $now);

        $course->setUpdatedAt($now);
        $this->entityManager->flush();

        return $section;
    }

    public function renameSection(Course $course, CourseSection $section, string $title): void
    {
        $this->assertSectionBelongsToCourse($course, $section);

        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            throw new \InvalidArgumentException('Section title cannot be empty.');
        }

        $now = new \DateTimeImmutable();
        $section->setTitle($cleanTitle);
        $section->setUpdatedAt($now);
        $course->setUpdatedAt($now);

        $this->entityManager->flush();
    }

    public function deleteSection(Course $course, CourseSection $section): void
    {
        $this->assertSectionBelongsToCourse($course, $section);

        $now = new \DateTimeImmutable();
        foreach ($this->lessons->findActiveBySection($section) as $lesson) {
            $lesson->setDeletedAt($now);
            $lesson->setUpdatedAt($now);
        }
        $section->setDeletedAt($now);
        $section->setUpdatedAt($now);

        $remaining = array_values(array_filter(
            $this->sections->findActiveByCourse($course),
            static fn (CourseSection $item): bool => $item->getId() !== $section->getId(),
        ));
        $this->reindexSections($remaining, $now);

        $this->recalculateCourseDuration($course, $now);
        $this->entityManager->flush();
    }

    public function moveSection(Course $course, CourseSection $section, string $direction): void
    {
        $this->assertSectionBelongsToCourse($course, $section);

        $items = $this->sections->findActiveByCourse($course);
        $reordered = $this->swapByDirection($items, $section, $direction);
        $now = new \DateTimeImmutable();

        $this->reindexSections($reordered, $now);
        $course->setUpdatedAt($now);
        $this->entityManager->flush();
    }

    public function addLesson(
        Course $course,
        CourseSection $section,
        string $title,
        ?string $description,
        LessonKind $kind,
        int $durationSeconds,
        bool $isFreePreview,
    ): Lesson {
        $this->assertSectionBelongsToCourse($course, $section);

        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            throw new \InvalidArgumentException('Lesson title is required.');
        }

        $now = new \DateTimeImmutable();
        $activeLessons = $this->lessons->findActiveBySection($section);

        $lesson = new Lesson();
        $lesson->setTitle($cleanTitle);
        $lesson->setDescription($description !== null && trim($description) !== '' ? trim($description) : null);
        $lesson->setKind($kind);
        $lesson->setDurationSeconds(max(0, $durationSeconds));
        $lesson->setIsFreePreview($isFreePreview);
        $lesson->setCreatedAt($now);
        $section->addLesson($lesson);
        $this->entityManager->persist($lesson);

        $activeLessons[] = $lesson;
        $this->reindexLessons($activeLessons, $now);

        $this->recalculateCourseDuration($course, $now);
        $this->entityManager->flush();

        return $lesson;
    }

    public function editLesson(
        Course $course,
        CourseSection $section,
        Lesson $lesson,
        string $title,
        ?string $description,
        LessonKind $kind,
        int $durationSeconds,
        bool $isFreePreview,
    ): void {
        $this->assertLessonBelongsToSection($course, $section, $lesson);

        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            throw new \InvalidArgumentException('Lesson title is required.');
        }

        $now = new \DateTimeImmutable();
        $lesson->setTitle($cleanTitle);
        $lesson->setDescription($description !== null && trim($description) !== '' ? trim($description) : null);
        $lesson->setKind($kind);
        $lesson->setDurationSeconds(max(0, $durationSeconds));
        $lesson->setIsFreePreview($isFreePreview);
        $lesson->setUpdatedAt($now);

        $this->recalculateCourseDuration($course, $now);
        $this->entityManager->flush();
    }

    public function deleteLesson(Course $course, CourseSection $section, Lesson $lesson): void
    {
        $this->assertLessonBelongsToSection($course, $section, $lesson);

        $now = new \DateTimeImmutable();
        $lesson->setDeletedAt($now);
        $lesson->setUpdatedAt($now);

        $remaining = array_values(array_filter(
            $this->lessons->findActiveBySection($section),
            static fn (Lesson $item): bool => $item->getId() !== $lesson->getId(),
        ));
        $this->reindexLessons($remaining, $now);

        $this->recalculateCourseDuration($course, $now);
        $this->entityManager->flush();
    }

    public function moveLesson(Course $course, CourseSection $section, Lesson $lesson, string $direction): void
    {
        $this->assertLessonBelongsToSection($course, $section, $lesson);

        $items = $this->lessons->findActiveBySection($section);
        $reordered = $this->swapByDirection($items, $lesson, $direction);
        $now = new \DateTimeImmutable();

        $this->reindexLessons($reordered, $now);
        $course->setUpdatedAt($now);
        $this->entityManager->flush();
    }

    public function toggleFreePreview(Course $course, CourseSection $section, Lesson $lesson): bool
    {
        $this->assertLessonBelongsToSection($course, $section, $lesson);

        $now = new \DateTimeImmutable();
        $next = !$lesson->isFreePreview();
        $lesson->setIsFreePreview($next);
        $lesson->setUpdatedAt($now);
        $course->setUpdatedAt($now);

        $this->entityManager->flush();

        return $next;
    }

    public function parseDurationSeconds(string $raw): int
    {
        $value = trim($raw);
        if ($value === '') {
            return 0;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        if (preg_match('/^(\d+):(\d{1,2})$/', $value, $matches)) {
            return ((int) $matches[1] * 60) + (int) $matches[2];
        }

        if (preg_match('/^(\d+):(\d{1,2}):(\d{1,2})$/', $value, $matches)) {
            return ((int) $matches[1] * 3600) + ((int) $matches[2] * 60) + (int) $matches[3];
        }

        if (preg_match('/^(\d+)\s*min/i', $value, $matches)) {
            return (int) $matches[1] * 60;
        }

        throw new \InvalidArgumentException('Enter duration in seconds (e.g. 600) or MM:SS (e.g. 10:00).');
    }

    public function formatDuration(int $seconds): string
    {
        $safe = max(0, $seconds);
        $hours = intdiv($safe, 3600);
        $minutes = intdiv($safe % 3600, 60);
        $secs = $safe % 60;

        if ($hours > 0) {
            return sprintf('%dh %02dm %02ds', $hours, $minutes, $secs);
        }

        return sprintf('%02d:%02d', $minutes, $secs);
    }

    private function assertSectionBelongsToCourse(Course $course, CourseSection $section): void
    {
        if ($course->isDeleted() || $section->isDeleted() || $section->getCourse()?->getId() !== $course->getId()) {
            throw new NotFoundHttpException('Section not found in this course.');
        }
    }

    private function assertLessonBelongsToSection(Course $course, CourseSection $section, Lesson $lesson): void
    {
        $this->assertSectionBelongsToCourse($course, $section);

        if ($lesson->isDeleted() || $lesson->getSection()?->getId() !== $section->getId()) {
            throw new NotFoundHttpException('Lesson not found in this section.');
        }
    }

    /**
     * @param list<CourseSection> $sections
     */
    private function reindexSections(array $sections, \DateTimeImmutable $now): void
    {
        foreach (array_values($sections) as $index => $section) {
            $position = $index + 1;
            if ($section->getPosition() !== $position) {
                $section->setPosition($position);
                $section->setUpdatedAt($now);
            }
        }
    }

    /**
     * @param list<Lesson> $lessons
     */
    private function reindexLessons(array $lessons, \DateTimeImmutable $now): void
    {
        foreach (array_values($lessons) as $index => $lesson) {
            $position = $index + 1;
            if ($lesson->getPosition() !== $position) {
                $lesson->setPosition($position);
                $lesson->setUpdatedAt($now);
            }
        }
    }

    /**
     * @template T of CourseSection|Lesson
     * @param list<T> $items
     * @param T       $targetItem
     * @return list<T>
     */
    private function swapByDirection(array $items, object $targetItem, string $direction): array
    {
        foreach ($items as $index => $item) {
            if ($item->getId() === $targetItem->getId()) {
                $swapIndex = $direction === 'down' ? $index + 1 : $index - 1;
                if (isset($items[$swapIndex])) {
                    [$items[$index], $items[$swapIndex]] = [$items[$swapIndex], $items[$index]];
                }
                break;
            }
        }

        return array_values($items);
    }

    private function recalculateCourseDuration(Course $course, \DateTimeImmutable $now): void
    {
        $total = 0;
        foreach ($this->sections->findActiveByCourse($course) as $section) {
            foreach ($this->lessons->findActiveBySection($section) as $lesson) {
                $total += $lesson->getDurationSeconds();
            }
        }

        $course->setTotalDurationSeconds($total);
        $course->setUpdatedAt($now);
    }
}
