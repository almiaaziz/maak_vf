<?php

namespace App\Service;

use App\Entity\AdminProfile;
use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\CourseStatus;
use App\Repository\AdminProfileRepository;
use App\Repository\CourseModerationEventRepository;
use App\Repository\CourseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Handles admin course moderation queue, curriculum review details, and workflow transitions.
 */
final readonly class AdminCourseModerationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CourseRepository $courses,
        private AdminProfileRepository $adminProfiles,
        private CourseModerationEventRepository $moderationEvents,
        private CurriculumManager $curriculumManager,
        private TeacherStatsProvider $statsProvider,
        private AuditLogger $auditLogger,
        #[Target('course_moderation')]
        private WorkflowInterface $courseModerationWorkflow,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listPendingQueue(): array
    {
        return array_map(
            fn (Course $course): array => $this->buildSummaryRow($course),
            $this->courses->findPendingModeration(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAllCourses(?string $statusFilter = null): array
    {
        $status = $statusFilter !== null && $statusFilter !== ''
            ? CourseStatus::tryFrom(strtoupper(trim($statusFilter)))
            : null;

        return array_map(
            fn (Course $course): array => $this->buildSummaryRow($course),
            $this->courses->findForAdminModeration($status),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function buildCourseDetail(Course $course): array
    {
        $summary = $this->buildSummaryRow($course);
        $sectionsTree = $this->curriculumManager->getCurriculumTree($course);
        $formattedSections = [];

        foreach ($sectionsTree as $entry) {
            $section = $entry['section'];
            $formattedLessons = [];
            foreach ($entry['lessons'] as $lesson) {
                $readyResources = [];
                foreach ($lesson->getResources() as $resource) {
                    if (!$resource->isReady()) {
                        continue;
                    }

                    $readyResources[] = [
                        'id' => $resource->getId(),
                        'originalFilename' => $resource->getOriginalFilename(),
                        'kind' => $resource->getKind()->value,
                        'kindLabel' => $resource->getKind()->label(),
                        'mimeType' => $resource->getMimeType(),
                        'sizeBytes' => $resource->getSizeBytes(),
                        'formattedSize' => $resource->getFormattedSize(),
                        'isVideo' => $resource->isVideo(),
                        'isPdf' => $resource->isPdf(),
                    ];
                }

                $formattedLessons[] = [
                    'id' => $lesson->getId(),
                    'title' => $lesson->getTitle(),
                    'description' => $lesson->getDescription(),
                    'kind' => $lesson->getKind()->value,
                    'duration' => $this->curriculumManager->formatDuration($lesson->getDurationSeconds()),
                    'isFreePreview' => $lesson->isFreePreview(),
                    'resources' => $readyResources,
                ];
            }

            $formattedSections[] = [
                'id' => $section->getId(),
                'title' => $section->getTitle(),
                'lessons' => $formattedLessons,
            ];
        }

        $history = array_map(
            static function (CourseModerationEvent $event): array {
                $admin = $event->getAdmin();

                return [
                    'fromStatus' => $event->getFromStatus()->value,
                    'toStatus' => $event->getToStatus()->value,
                    'action' => $event->getActionLabel(),
                    'rawAction' => $event->getAction(),
                    'reason' => $event->getReason(),
                    'createdAt' => $event->getCreatedAt(),
                    'adminName' => $admin instanceof AdminProfile
                        ? ($admin->getDisplayName() ?: 'MAAK Admin')
                        : 'Teacher',
                ];
            },
            $this->moderationEvents->findForCourse($course),
        );

        $isDeleted = $course->isDeleted();

        return [
            ...$summary,
            'shortDescription' => $course->getShortDescription() ?? '',
            'description' => $course->getDescription() ?? '',
            'objectives' => $course->getLearningObjectives(),
            'prerequisites' => $course->getPrerequisites(),
            'sections' => $formattedSections,
            'moderationHistory' => $history,
            'isDeleted' => $isDeleted,
            'canApprove' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'approve'),
            'canRequestChanges' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'request_changes'),
            'canReject' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'reject'),
            'canPublish' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'publish'),
            'canUnpublish' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'unpublish'),
            'canSuspend' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'suspend'),
            'canRestore' => !$isDeleted && $this->courseModerationWorkflow->can($course, 'restore'),
        ];
    }

    public function approve(Course $course, User $adminUser, ?string $note = null): void
    {
        $this->applyAdminTransition(
            course: $course,
            transition: 'approve',
            adminUser: $adminUser,
            reason: $note !== null && trim($note) !== '' ? trim($note) : 'Approved by course moderation.',
        );
    }

    public function publish(Course $course, User $adminUser): void
    {
        $now = new \DateTimeImmutable();
        $course->setPublishedAt($now);

        $this->applyAdminTransition(
            course: $course,
            transition: 'publish',
            adminUser: $adminUser,
            reason: 'Published to marketplace catalogue.',
        );
    }

    public function requestChanges(Course $course, User $adminUser, string $reason): void
    {
        $trimmed = $this->requireReason($reason, 'Please enter feedback explaining the requested changes.');

        $this->applyAdminTransition(
            course: $course,
            transition: 'request_changes',
            adminUser: $adminUser,
            reason: $trimmed,
        );
    }

    public function reject(Course $course, User $adminUser, string $reason): void
    {
        $trimmed = $this->requireReason($reason, 'A rejection reason is required.');

        $this->applyAdminTransition(
            course: $course,
            transition: 'reject',
            adminUser: $adminUser,
            reason: $trimmed,
        );
    }

    public function unpublish(Course $course, User $adminUser, ?string $reason = null): void
    {
        $clean = $reason !== null && trim($reason) !== ''
            ? trim($reason)
            : 'Unpublished from public catalogue by administrator.';

        $this->applyAdminTransition(
            course: $course,
            transition: 'unpublish',
            adminUser: $adminUser,
            reason: $clean,
        );
    }

    public function suspend(Course $course, User $adminUser, ?string $reason = null): void
    {
        $clean = $reason !== null && trim($reason) !== ''
            ? trim($reason)
            : 'Suspended by administrator.';

        $this->applyAdminTransition(
            course: $course,
            transition: 'suspend',
            adminUser: $adminUser,
            reason: $clean,
        );
    }

    public function restore(Course $course, User $adminUser, ?string $reason = null): void
    {
        $clean = $reason !== null && trim($reason) !== ''
            ? trim($reason)
            : 'Restored to unpublished status by administrator.';

        $this->applyAdminTransition(
            course: $course,
            transition: 'restore',
            adminUser: $adminUser,
            reason: $clean,
        );
    }

    private function applyAdminTransition(
        Course $course,
        string $transition,
        User $adminUser,
        ?string $reason,
    ): void {
        if ($course->isDeleted()) {
            throw new \DomainException('Deleted courses cannot be moderated.');
        }

        if (!$this->courseModerationWorkflow->can($course, $transition)) {
            throw new \DomainException(sprintf(
                'Action "%s" is not allowed while the course status is %s.',
                str_replace('_', ' ', $transition),
                $course->getStatus()->value,
            ));
        }

        $fromStatus = $course->getStatus()->value;
        $adminProfile = $this->adminProfiles->findOneBy(['user' => $adminUser]);

        $this->courseModerationWorkflow->apply($course, $transition, [
            'admin' => $adminProfile,
            'action' => $transition,
            'reason' => $reason,
        ]);

        $course->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'COURSE_'.strtoupper($transition),
            entityType: 'Course',
            entityId: $course->getId(),
            before: ['status' => $fromStatus],
            after: [
                'status' => $course->getStatus()->value,
                'reason' => $reason,
            ],
            actor: $adminUser,
        );
    }

    private function requireReason(string $reason, string $emptyMessage): string
    {
        $trimmed = trim($reason);
        if ($trimmed === '') {
            throw new \InvalidArgumentException($emptyMessage);
        }

        if (mb_strlen($trimmed) > 500) {
            throw new \InvalidArgumentException('Reason must be 500 characters or fewer.');
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSummaryRow(Course $course): array
    {
        $teacher = $course->getTeacher();
        $teacherName = $teacher instanceof TeacherProfile
            ? $this->statsProvider->getTeacherName($teacher)
            : 'Teacher';
        $teacherUniversity = $teacher instanceof TeacherProfile
            ? ($teacher->getUniversity() ?: 'Not specified')
            : 'Not specified';

        $sectionsTree = $this->curriculumManager->getCurriculumTree($course);
        $lessonCount = 0;
        foreach ($sectionsTree as $entry) {
            $lessonCount += count($entry['lessons']);
        }

        $levelNames = [];
        foreach ($course->getLevels() as $level) {
            if ($level->getName()) {
                $levelNames[] = $level->getName();
            }
        }

        $priceMinor = $course->getPriceMinor() ?? 0;
        $currency = $course->getCurrency() ?? 'TND';

        return [
            'id' => $course->getId(),
            'title' => $course->getTitle() ?? '',
            'language' => $course->getLanguage() ?? '',
            'subject' => $course->getSubject()?->getName() ?? 'Unassigned',
            'schoolLevels' => $levelNames,
            'teacherName' => $teacherName,
            'teacherUniversity' => $teacherUniversity,
            'teacherVerified' => $teacher instanceof TeacherProfile && $this->statsProvider->isTeacherVerified($teacher),
            'priceMinor' => $priceMinor,
            'currency' => $currency,
            'priceFormatted' => $this->statsProvider->formatPriceMinor($priceMinor, $currency),
            'lessonCount' => $lessonCount,
            'sectionCount' => count($sectionsTree),
            'durationFormatted' => $this->curriculumManager->formatDuration($course->getTotalDurationSeconds()),
            'submittedAt' => $course->getSubmittedAt(),
            'publishedAt' => $course->getPublishedAt(),
            'createdAt' => $course->getCreatedAt(),
            'status' => $course->getStatus()->value,
        ];
    }
}
