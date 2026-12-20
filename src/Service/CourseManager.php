<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Entity\TeacherProfile;
use App\Enum\CourseStatus;
use App\Repository\CourseModerationEventRepository;
use App\Repository\CourseRepository;
use App\Repository\CourseSectionRepository;
use App\Repository\LessonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Workflow\TransitionBlocker;
use Symfony\Component\Workflow\WorkflowInterface;

final readonly class CourseManager
{
    private const ALLOWED_THUMBNAIL_MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CourseRepository $courses,
        private CourseSectionRepository $sections,
        private LessonRepository $lessons,
        private CourseModerationEventRepository $moderationEvents,
        private Filesystem $filesystem,
        private CurriculumManager $curriculumManager,
        private TeacherStatsProvider $statsProvider,
        #[Target('course_moderation')]
        private WorkflowInterface $courseModerationWorkflow,
        #[Autowire('%kernel.project_dir%/storage/course_thumbnails')]
        private string $thumbnailDirectory,
    ) {}

    /**
     * @return list<Course>
     */
    public function listActiveForTeacher(TeacherProfile $teacher): array
    {
        return $this->courses->findActiveByTeacher($teacher);
    }

    /**
     * Aggregates real course/curriculum metrics, activity feed, checklist, and attention items
     * for the teacher studio dashboard.
     *
     * @return array<string, mixed>
     */
    public function getDashboardSummary(?TeacherProfile $teacher): array
    {
        $statusCounts = [];
        foreach (CourseStatus::cases() as $status) {
            $statusCounts[$status->value] = 0;
        }

        if (!$teacher instanceof TeacherProfile) {
            $checklist = $this->buildTeacherChecklist(null, [], 0);

            return [
                'courses' => [],
                'statusCounts' => $statusCounts,
                'courseRows' => [],
                'needsAttention' => [],
                'studentsCount' => null,
                'monthlyRevenueMinor' => null,
                'averageRating' => null,
                'reviewsCount' => 0,
                'totalLessons' => 0,
                'totalSections' => 0,
                'totalDurationFormatted' => '00:00',
                'activityFeed' => [],
                'checklist' => $checklist['items'],
                'completedSteps' => $checklist['completed'],
                'totalSteps' => $checklist['total'],
                'completionPercent' => $checklist['percent'],
            ];
        }

        $courses = $this->courses->findActiveByTeacher($teacher);
        $courseRows = [];
        $needsAttention = [];
        $activityEvents = [];
        $totalLessons = 0;
        $totalSections = 0;
        $totalDurationSeconds = 0;

        if ($teacher->getVerifiedAt() instanceof \DateTimeImmutable) {
            $activityEvents[] = [
                'label' => 'Teacher verification approved',
                'detail' => 'Your university credentials were verified.',
                'date' => $teacher->getVerifiedAt(),
                'tone' => 'success',
                'courseId' => null,
            ];
        }

        foreach ($courses as $course) {
            $status = $course->getStatus();
            $statusCounts[$status->value] = ($statusCounts[$status->value] ?? 0) + 1;

            $activeSections = $this->sections->findActiveByCourse($course);
            $sectionCount = count($activeSections);
            $lessonCount = 0;
            foreach ($activeSections as $section) {
                $lessonCount += count($this->lessons->findActiveBySection($section));
            }

            $totalSections += $sectionCount;
            $totalLessons += $lessonCount;
            $totalDurationSeconds += $course->getTotalDurationSeconds();

            $reason = $this->getLastModerationReason($course);
            $currency = $course->getCurrency() ?? 'TND';
            $priceMinor = $course->getPriceMinor() ?? 0;

            $courseRows[] = [
                'course' => $course,
                'sectionCount' => $sectionCount,
                'lessonCount' => $lessonCount,
                'durationFormatted' => $this->curriculumManager->formatDuration($course->getTotalDurationSeconds()),
                'priceFormatted' => $this->statsProvider->formatPriceMinor($priceMinor, $currency),
                'coverImage' => $this->resolveFallbackCoverImage($course),
                'gradientVariant' => (($course->getId() ?? 0) % 3) + 1,
                'changesRequestedReason' => $reason,
            ];

            if ($status === CourseStatus::CHANGES_REQUESTED) {
                $needsAttention[] = [
                    'course' => $course,
                    'issueType' => 'changes_requested',
                    'message' => $reason ?? 'Moderation requested changes on this course.',
                    'isPlaceholderReason' => false,
                    'actionLabel' => 'Fix & resubmit →',
                ];
            } elseif ($status === CourseStatus::SUSPENDED) {
                $needsAttention[] = [
                    'course' => $course,
                    'issueType' => 'changes_requested',
                    'message' => $reason ?? 'Course suspended by moderation.',
                    'isPlaceholderReason' => false,
                    'actionLabel' => 'View history →',
                ];
            } elseif ($status === CourseStatus::DRAFT && $lessonCount === 0) {
                $needsAttention[] = [
                    'course' => $course,
                    'issueType' => 'draft_no_lessons',
                    'message' => $sectionCount === 0
                        ? 'Draft has no sections or lessons yet.'
                        : 'Draft has sections, but no lessons added yet.',
                    'isPlaceholderReason' => false,
                    'actionLabel' => 'Add lessons →',
                ];
            }

            if ($course->getPublishedAt() instanceof \DateTimeImmutable) {
                $activityEvents[] = [
                    'label' => sprintf('Published "%s"', $course->getTitle()),
                    'detail' => sprintf('%d sections · %d lessons', $sectionCount, $lessonCount),
                    'date' => $course->getPublishedAt(),
                    'tone' => 'success',
                    'courseId' => $course->getId(),
                ];
            } elseif ($course->getSubmittedAt() instanceof \DateTimeImmutable) {
                $activityEvents[] = [
                    'label' => sprintf(
                        $status === CourseStatus::CHANGES_REQUESTED ? 'Changes requested on "%s"' : 'Submitted "%s" for review',
                        $course->getTitle(),
                    ),
                    'detail' => $status === CourseStatus::CHANGES_REQUESTED ? 'Update curriculum and resubmit.' : 'Waiting in admin moderation queue.',
                    'date' => $course->getSubmittedAt(),
                    'tone' => $status === CourseStatus::CHANGES_REQUESTED ? 'warning' : 'info',
                    'courseId' => $course->getId(),
                ];
            } elseif ($course->getCreatedAt() instanceof \DateTimeImmutable) {
                $activityEvents[] = [
                    'label' => sprintf('Created draft "%s"', $course->getTitle()),
                    'detail' => $lessonCount > 0 ? sprintf('%d lessons added', $lessonCount) : 'Ready for sections and lessons.',
                    'date' => $course->getUpdatedAt() ?? $course->getCreatedAt(),
                    'tone' => 'neutral',
                    'courseId' => $course->getId(),
                ];
            }
        }

        usort($activityEvents, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);

        $teacherStats = $this->statsProvider->getTeacherDashboardStats($teacher);
        $checklist = $this->buildTeacherChecklist($teacher, $courses, $totalLessons);

        return [
            'courses' => $courses,
            'statusCounts' => $teacherStats['statusCounts'],
            'courseRows' => $courseRows,
            'needsAttention' => $needsAttention,
            'studentsCount' => $teacherStats['studentsCount'],
            'monthlyRevenueMinor' => $teacherStats['monthlyRevenueMinor'],
            'averageRating' => $teacherStats['averageRating'],
            'reviewsCount' => $teacherStats['reviewsCount'],
            'totalLessons' => $totalLessons,
            'totalSections' => $totalSections,
            'totalDurationFormatted' => $this->curriculumManager->formatDuration($totalDurationSeconds),
            'activityFeed' => array_slice($activityEvents, 0, 5),
            'checklist' => $checklist['items'],
            'completedSteps' => $checklist['completed'],
            'totalSteps' => $checklist['total'],
            'completionPercent' => $checklist['percent'],
        ];
    }

    private function resolveFallbackCoverImage(Course $course): string
    {
        $text = strtolower(trim(
            ($course->getSubject()?->getName() ?? '').' '.($course->getTitle() ?? '').' '.($course->getLanguage() ?? '')
        ));
        if (str_contains($text, 'physics') || str_contains($text, 'chem') || str_contains($text, 'bio')) {
            return 'course-science.jpg';
        }
        if (str_contains($text, 'english') || str_contains($text, 'french') || str_contains($text, 'grammar')) {
            return 'course-english.jpg';
        }

        return 'course-math.jpg';
    }

    /**
     * @param list<Course> $courses
     * @return array{
     *     items: list<array{title: string, done: bool, route: ?string, routeParams: array<string, mixed>, cta: string}>,
     *     completed: int,
     *     total: int,
     *     percent: int,
     * }
     */
    private function buildTeacherChecklist(?TeacherProfile $teacher, array $courses, int $totalLessons): array
    {
        $isVerified = $this->statsProvider->isTeacherVerified($teacher);
        $hasBio = $teacher instanceof TeacherProfile && trim((string) $teacher->getBio()) !== '';
        $hasPhoto = $this->statsProvider->getTeacherPhotoUrl($teacher) !== null;
        $hasCourse = $courses !== [];
        $hasSubmittedOrPublished = false;

        foreach ($courses as $course) {
            if (in_array($course->getStatus(), [CourseStatus::PENDING_REVIEW, CourseStatus::APPROVED, CourseStatus::PUBLISHED], true)) {
                $hasSubmittedOrPublished = true;
                break;
            }
        }

        $firstCourse = $courses[0] ?? null;

        $items = [
            [
                'title' => 'Verify your university student account',
                'done' => $isVerified,
                'route' => 'app_teacher_verification',
                'routeParams' => [],
                'cta' => 'Verify',
            ],
            [
                'title' => 'Add your public teaching bio',
                'done' => $hasBio,
                'route' => 'app_teacher_profile',
                'routeParams' => [],
                'cta' => 'Profile',
            ],
            [
                'title' => 'Upload an optional profile photo',
                'done' => $hasPhoto,
                'route' => 'app_teacher_profile',
                'routeParams' => [],
                'cta' => 'Photo',
            ],
            [
                'title' => 'Create your first course draft',
                'done' => $hasCourse,
                'route' => $isVerified ? 'app_teacher_course_new' : 'app_teacher_verification',
                'routeParams' => [],
                'cta' => $isVerified ? 'Create' : 'Locked',
            ],
            [
                'title' => 'Build sections and add video/PDF lessons',
                'done' => $totalLessons > 0,
                'route' => $firstCourse instanceof Course && $firstCourse->getId() ? 'app_teacher_course_curriculum' : null,
                'routeParams' => $firstCourse instanceof Course && $firstCourse->getId() ? ['id' => $firstCourse->getId()] : [],
                'cta' => 'Builder',
            ],
            [
                'title' => 'Submit a course for moderation',
                'done' => $hasSubmittedOrPublished,
                'route' => 'app_teacher_section',
                'routeParams' => ['section' => 'courses'],
                'cta' => 'Courses',
            ],
        ];

        $completed = count(array_filter($items, static fn (array $item): bool => $item['done']));
        $total = count($items);
        $percent = $total > 0 ? (int) round(($completed / $total) * 100) : 0;

        return [
            'items' => $items,
            'completed' => $completed,
            'total' => $total,
            'percent' => $percent,
        ];
    }

    public function create(TeacherProfile $teacher, Course $course, ?UploadedFile $thumbnail): void
    {
        $course->setTeacher($teacher);
        $course->setStatus(CourseStatus::DRAFT);
        $course->setCreatedAt(new \DateTimeImmutable());

        if ($thumbnail instanceof UploadedFile) {
            $course->setThumbnailKey($this->storeThumbnail($thumbnail, null));
        }

        $this->entityManager->persist($course);
        $this->entityManager->flush();
    }

    public function update(Course $course, ?UploadedFile $thumbnail): void
    {
        $course->setUpdatedAt(new \DateTimeImmutable());

        if ($thumbnail instanceof UploadedFile) {
            $course->setThumbnailKey($this->storeThumbnail($thumbnail, $course->getThumbnailKey()));
        }

        $this->entityManager->flush();
    }

    public function submitForReview(Course $course): void
    {
        $blockers = $this->getSubmissionBlockers($course);
        if ($blockers !== []) {
            throw new \DomainException(implode(' ', $blockers));
        }

        $isResubmission = $course->getStatus() === CourseStatus::CHANGES_REQUESTED;
        $this->courseModerationWorkflow->apply($course, 'submit_for_review', [
            'admin' => null,
            'action' => $isResubmission ? 'resubmit_for_review' : 'submit_for_review',
            'reason' => null,
        ]);

        $now = new \DateTimeImmutable();
        $course->setSubmittedAt($now);
        $course->setUpdatedAt($now);

        $this->entityManager->flush();
    }

    public function canSubmitForReview(Course $course): bool
    {
        return $this->courseModerationWorkflow->can($course, 'submit_for_review');
    }

    /**
     * Returns human-readable reasons why the course cannot enter PENDING_REVIEW yet.
     *
     * @return list<string>
     */
    public function getSubmissionBlockers(Course $course): array
    {
        $blockerList = $this->courseModerationWorkflow->buildTransitionBlockerList($course, 'submit_for_review');
        if ($blockerList->isEmpty()) {
            return [];
        }

        $messages = [];
        foreach ($blockerList as $blocker) {
            if ($blocker->getCode() === TransitionBlocker::BLOCKED_BY_MARKING) {
                $messages[] = sprintf(
                    'Only courses in DRAFT or CHANGES_REQUESTED status can be submitted for review (current status: %s).',
                    $course->getStatus()->value,
                );
                continue;
            }

            $messages[] = $blocker->getMessage();
        }

        return array_values(array_unique($messages));
    }

    /**
     * Returns the latest moderation feedback reason when a course is in CHANGES_REQUESTED status.
     */
    public function getLastChangesRequestedReason(Course $course): ?string
    {
        if ($course->getStatus() !== CourseStatus::CHANGES_REQUESTED) {
            return null;
        }

        $event = $this->moderationEvents->findLatestForCourseAndStatus($course, CourseStatus::CHANGES_REQUESTED);

        return $event?->getReason();
    }

    public function getLastModerationReason(Course $course): ?string
    {
        if (!in_array($course->getStatus(), [
            CourseStatus::CHANGES_REQUESTED,
            CourseStatus::SUSPENDED,
            CourseStatus::UNPUBLISHED,
            CourseStatus::ARCHIVED,
        ], true)) {
            return null;
        }

        $event = $this->moderationEvents->findLatestForCourse($course);
        if (!$event instanceof CourseModerationEvent) {
            return null;
        }

        return $event->getReason();
    }

    /**
     * @return list<CourseModerationEvent>
     */
    public function getModerationHistory(Course $course): array
    {
        return $this->moderationEvents->findForCourse($course);
    }

    public function archive(Course $course): void
    {
        $now = new \DateTimeImmutable();
        if ($this->courseModerationWorkflow->can($course, 'archive')) {
            $this->courseModerationWorkflow->apply($course, 'archive', [
                'admin' => null,
                'action' => 'archive',
                'reason' => null,
            ]);
        } else {
            $course->setStatus(CourseStatus::ARCHIVED);
        }
        $course->setDeletedAt($now);
        $course->setUpdatedAt($now);

        $this->entityManager->flush();
    }

    private function storeThumbnail(UploadedFile $file, ?string $previousKey): string
    {
        $mimeType = (string) $file->getMimeType();
        $extension = self::ALLOWED_THUMBNAIL_MIME_EXTENSIONS[$mimeType] ?? 'jpg';

        $this->filesystem->mkdir($this->thumbnailDirectory);

        $storageKey = bin2hex(random_bytes(16)).'.'.$extension;
        $file->move($this->thumbnailDirectory, $storageKey);

        if ($previousKey !== null && $previousKey !== '') {
            $previousPath = $this->thumbnailDirectory.DIRECTORY_SEPARATOR.basename($previousKey);
            if ($this->filesystem->exists($previousPath)) {
                $this->filesystem->remove($previousPath);
            }
        }

        return $storageKey;
    }
}
