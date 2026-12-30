<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\TeacherProfile;
use App\Enum\CourseStatus;
use App\Enum\VerificationStatus;
use App\Repository\CourseRepository;
use App\Repository\EnrollmentRepository;
use App\Repository\ReviewRepository;
use App\Repository\CourseSectionRepository;
use App\Repository\LessonRepository;
use App\Repository\TeacherProfileRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Shared single source of truth for TeacherProfile & Course data and metrics
 * across the teacher dashboard, My Courses, home page, catalogue, course detail,
 * and public teacher profile pages.
 */
final readonly class TeacherStatsProvider
{
    private const AVATAR_PALETTE_SIZE = 8;

    public function __construct(
        private CourseRepository $courses,
        private CourseSectionRepository $sections,
        private LessonRepository $lessons,
        private TeacherProfileRepository $teachers,
        private CurriculumManager $curriculumManager,
        private TeacherProfileManager $profileManager,
        private UrlGeneratorInterface $urlGenerator,
        private EnrollmentRepository $enrollments,
        private ReviewRepository $reviews,
    ) {}

    public function getTeacherName(TeacherProfile $teacher): string
    {
        $name = trim(($teacher->getFirstName() ?? '').' '.($teacher->getLastName() ?? ''));

        return $name !== '' ? $name : ($teacher->getUser()?->getUserIdentifier() ?? 'Teacher');
    }

    public function getTeacherInitials(TeacherProfile $teacher): string
    {
        $first = mb_substr(trim((string) $teacher->getFirstName()), 0, 1);
        $last = mb_substr(trim((string) $teacher->getLastName()), 0, 1);
        $initials = mb_strtoupper($first.$last);

        if ($initials !== '') {
            return $initials;
        }

        $fallback = mb_strtoupper(mb_substr((string) ($teacher->getUser()?->getUserIdentifier() ?? 'T'), 0, 1));

        return $fallback !== '' ? $fallback : 'T';
    }

    public function getTeacherAvatarTone(TeacherProfile|int|string|null $teacher): int
    {
        if ($teacher instanceof TeacherProfile) {
            if ($teacher->getId() !== null) {
                return abs($teacher->getId()) % self::AVATAR_PALETTE_SIZE;
            }

            $seed = $teacher->getUser()?->getUserIdentifier() ?? $this->getTeacherName($teacher);

            return abs(crc32(strtolower(trim($seed)))) % self::AVATAR_PALETTE_SIZE;
        }

        if (is_int($teacher)) {
            return abs($teacher) % self::AVATAR_PALETTE_SIZE;
        }

        if (is_string($teacher) && ctype_digit($teacher)) {
            return abs((int) $teacher) % self::AVATAR_PALETTE_SIZE;
        }

        $seed = is_string($teacher) && trim($teacher) !== '' ? trim($teacher) : 'teacher';

        return abs(crc32(strtolower($seed))) % self::AVATAR_PALETTE_SIZE;
    }

    public function getTeacherPhotoUrl(?TeacherProfile $teacher): ?string
    {
        if (!$teacher instanceof TeacherProfile || $teacher->getId() === null) {
            return null;
        }

        $photoKey = $teacher->getPhotoKey();
        if (!$this->profileManager->photoExists($photoKey)) {
            return null;
        }

        return $this->urlGenerator->generate('app_teacher_photo', [
            'id' => $teacher->getId(),
            'photoKey' => basename((string) $photoKey),
        ]);
    }

    public function getTeacherVerificationStatus(?TeacherProfile $teacher): string
    {
        if (!$teacher instanceof TeacherProfile) {
            return VerificationStatus::NOT_SUBMITTED->value;
        }

        $raw = strtoupper(trim((string) $teacher->getVerificationStatus()));

        return VerificationStatus::tryFrom($raw)?->value ?? VerificationStatus::NOT_SUBMITTED->value;
    }

    public function isTeacherVerified(?TeacherProfile $teacher): bool
    {
        return $this->getTeacherVerificationStatus($teacher) === VerificationStatus::VERIFIED->value;
    }

    public function formatPriceMinor(int $priceMinor, string $currency): string
    {
        $divisor = $currency === 'TND' ? 1000 : 100;
        $decimals = $currency === 'TND' ? 3 : 2;

        return number_format($priceMinor / $divisor, $decimals).' '.$currency;
    }

    /**
     * @return array<string, int>
     */
    public function getCourseStatusCounts(TeacherProfile $teacher): array
    {
        $counts = [];
        foreach (CourseStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        foreach ($this->courses->findActiveByTeacher($teacher) as $course) {
            $key = $course->getStatus()->value;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    public function getPublishedCourseCount(TeacherProfile $teacher): int
    {
        return count($this->courses->findPublishedByTeacher($teacher));
    }

    public function getStudentCountForTeacher(TeacherProfile $teacher): ?int
    {
                return $this->enrollments->countForTeacher($teacher);
    }

    public function getMonthlyRevenueMinorForTeacher(TeacherProfile $teacher): ?int
    {
        // PLACEHOLDER: Query PurchaseRepository for current month PAID purchases once Purchase exists.
        return null;
    }

    public function getAverageRatingForTeacher(TeacherProfile $teacher): ?float
    {
        // PLACEHOLDER: Aggregate ReviewRepository ratings across teacher courses once Review exists.
                return $this->reviews->getRatingSummaryForTeacher($teacher)['average'];
    }

    public function getReviewCountForTeacher(TeacherProfile $teacher): int
    {
        // PLACEHOLDER: Count ReviewRepository entries across teacher courses once Review exists.
                return $this->reviews->getRatingSummaryForTeacher($teacher)['count'];
    }

    /**
     * Shared metrics payload for a teacher's own dashboard and summary cards.
     *
     * @return array{
     *     teacherName: string,
     *     teacherInitials: string,
     *     verificationStatus: string,
     *     isVerified: bool,
     *     statusCounts: array<string, int>,
     *     publishedCourseCount: int,
     *     studentsCount: ?int,
     *     monthlyRevenueMinor: ?int,
     *     averageRating: ?float,
     *     reviewsCount: int,
     * }
     */
    public function getTeacherDashboardStats(TeacherProfile $teacher): array
    {
        $statusCounts = $this->getCourseStatusCounts($teacher);

        return [
            'teacherName' => $this->getTeacherName($teacher),
            'teacherInitials' => $this->getTeacherInitials($teacher),
            'teacherPhotoUrl' => $this->getTeacherPhotoUrl($teacher),
            'teacherAvatarTone' => $this->getTeacherAvatarTone($teacher),
            'verificationStatus' => $this->getTeacherVerificationStatus($teacher),
            'isVerified' => $this->isTeacherVerified($teacher),
            'statusCounts' => $statusCounts,
            'publishedCourseCount' => $statusCounts[CourseStatus::PUBLISHED->value] ?? 0,
            'studentsCount' => $this->getStudentCountForTeacher($teacher),
            'monthlyRevenueMinor' => $this->getMonthlyRevenueMinorForTeacher($teacher),
            'averageRating' => $this->getAverageRatingForTeacher($teacher),
            'reviewsCount' => $this->getReviewCountForTeacher($teacher),
        ];
    }

    /**
     * Public profile + PUBLISHED-only courses for `/teachers/{id}`.
     *
     * @return ?array{
     *     id: int,
     *     name: string,
     *     initials: string,
     *     level: string,
     *     field: string,
     *     university: string,
     *     studyYear: ?int,
     *     bio: string,
     *     verificationStatus: string,
     *     isVerified: bool,
     *     rating: ?float,
     *     reviewsCount: int,
     *     publishedCourseCount: int,
     *     studentCount: int,
     *     courses: list<array<string, mixed>>,
     * }
     */
    public function getTeacherPublicProfile(int $teacherId): ?array
    {
        $teacher = $this->teachers->find($teacherId);
        if (!$teacher instanceof TeacherProfile || $teacher->getId() === null || !$this->isTeacherVerified($teacher)) {
            return null;
        }

        $publishedCourses = $this->courses->findPublishedByTeacher($teacher);
        $formattedCourses = array_map(
            fn (Course $course): array => $this->formatPublicCourse($course),
            $publishedCourses,
        );

        return [
            'id' => $teacher->getId(),
            'name' => $this->getTeacherName($teacher),
            'initials' => $this->getTeacherInitials($teacher),
            'photoUrl' => $this->getTeacherPhotoUrl($teacher),
            'avatarTone' => $this->getTeacherAvatarTone($teacher),
            'level' => $teacher->getAcademicDegree() ?: 'University student',
            'field' => $teacher->getFieldOfStudy() ?: 'General studies',
            'university' => $teacher->getUniversity() ?: 'Not specified',
            'studyYear' => $teacher->getStudyYear(),
            'bio' => $teacher->getBio() ?: 'This teacher has not added a public bio yet.',
            'verificationStatus' => $this->getTeacherVerificationStatus($teacher),
            'isVerified' => true,
            'rating' => $this->getAverageRatingForTeacher($teacher),
            'reviewsCount' => $this->getReviewCountForTeacher($teacher),
            'publishedCourseCount' => count($formattedCourses),
            'studentCount' => $this->getStudentCountForTeacher($teacher) ?? 0,
            'courses' => $formattedCourses,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatPublicCourse(Course $course, bool $includeCurriculum = false): array
    {
        $teacher = $course->getTeacher();
        $teacherId = $teacher instanceof TeacherProfile ? $teacher->getId() : null;
        $teacherName = $teacher instanceof TeacherProfile ? $this->getTeacherName($teacher) : 'MAAK Teacher';
        $teacherInitials = $teacher instanceof TeacherProfile ? $this->getTeacherInitials($teacher) : 'MK';
        $teacherPhotoUrl = $this->getTeacherPhotoUrl($teacher);
        $teacherAvatarTone = $this->getTeacherAvatarTone($teacher ?? $teacherName);

        $activeSections = $this->sections->findActiveByCourse($course);
        $lessonCount = 0;
        $formattedSections = [];

        foreach ($activeSections as $section) {
            $activeLessons = $this->lessons->findActiveBySection($section);
            $lessonCount += count($activeLessons);

            if ($includeCurriculum) {
                $formattedLessons = [];
                foreach ($activeLessons as $lesson) {
                    $formattedLessons[] = [
                        'id' => $lesson->getId(),
                        'title' => $lesson->getTitle(),
                        'type' => $lesson->getKind()->value === 'VIDEO' ? 'Video' : 'Document',
                        'kind' => $lesson->getKind()->value,
                        'duration' => $this->curriculumManager->formatDuration($lesson->getDurationSeconds()),
                        'isFreePreview' => $lesson->isFreePreview(),
                    ];
                }

                $formattedSections[] = [
                    'id' => $section->getId(),
                    'title' => $section->getTitle(),
                    'lessons' => $formattedLessons,
                ];
            }
        }

        $priceMinor = $course->getPriceMinor() ?? 0;
                $ratingSummary = $this->reviews->getRatingSummaryForCourse($course);
        $currency = $course->getCurrency() ?? 'TND';
        $divisor = $currency === 'TND' ? 1000 : 100;
        $subject = $course->getSubject();
        $levelNames = [];
        foreach ($course->getLevels() as $level) {
            $levelName = $level->getName();
            if ($levelName !== null && $levelName !== '') {
                $levelNames[] = $levelName;
            }
        }

        return [
            'id' => $course->getId(),
            'title' => $course->getTitle(),
            'subtitle' => $course->getShortDescription(),
            'description' => $course->getDescription(),
            'subject' => $subject?->getName(),
            'subjectId' => $subject?->getId(),
            'levels' => $levelNames,
            'level' => $levelNames !== [] ? implode(' · ', $levelNames) : null,
            'language' => $course->getLanguage(),
            'teacher' => $teacherName,
            'teacherId' => $teacherId,
            'teacherInitials' => $teacherInitials,
            'teacherPhotoUrl' => $teacherPhotoUrl,
            'teacherAvatarTone' => $teacherAvatarTone,
            'teacherVerified' => $teacher instanceof TeacherProfile && $this->isTeacherVerified($teacher),
            'priceMinor' => $priceMinor,
            'price' => $priceMinor / $divisor,
            'currency' => $currency,
            'priceFormatted' => $this->formatPriceMinor($priceMinor, $currency),
            // PLACEHOLDER: Review entity is not implemented yet.
            'rating' => $ratingSummary['average'],
            'reviews' => $ratingSummary['count'],
            'duration' => $this->curriculumManager->formatDuration($course->getTotalDurationSeconds()),
            'lessonCount' => $lessonCount,
            'sectionCount' => count($activeSections),
            // PLACEHOLDER fallback image until thumbnail delivery route is added for storage/course_thumbnails.
            'image' => 'course-math.jpg',
            'objectives' => $course->getLearningObjectives(),
            'prerequisites' => $course->getPrerequisites(),
            'sections' => $formattedSections,
            'publishedTimestamp' => ($course->getPublishedAt() ?? $course->getCreatedAt())?->getTimestamp() ?? 0,
        ];
    }
}
