<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\Review;
use App\Entity\SchoolLevel;
use App\Entity\Subject;
use App\Entity\TeacherProfile;
use App\Repository\CourseRepository;
use App\Repository\LessonRepository;
use App\Repository\ParentProfileRepository;
use App\Repository\ReviewRepository;
use App\Repository\SchoolLevelRepository;
use App\Repository\SubjectRepository;
use App\Repository\TeacherProfileRepository;

/**
 * Provides public home, catalogue, course detail, and public teacher pages
 * directly from PostgreSQL (PUBLISHED courses of VERIFIED teachers only).
 */
final readonly class CatalogueProvider
{
    private const LANGUAGES = ['Arabic', 'French', 'English'];

    public function __construct(
        private CourseRepository $courses,
        private LessonRepository $lessons,
        private TeacherProfileRepository $teachers,
        private ParentProfileRepository $parents,
        private ReviewRepository $reviews,
        private SubjectRepository $subjects,
        private SchoolLevelRepository $schoolLevels,
        private TeacherStatsProvider $statsProvider,
    ) {}

    /**
     * @return list<string>
     */
    public function getSubjects(): array
    {
        return array_values(array_filter(array_map(
            static fn (Subject $subject): string => (string) $subject->getName(),
            $this->subjects->findActiveOrdered(),
        ), static fn (string $name): bool => $name !== ''));
    }

    /**
     * @return list<string>
     */
    public function getLevels(): array
    {
        return array_values(array_filter(array_map(
            static fn (SchoolLevel $level): string => (string) $level->getName(),
            $this->schoolLevels->findActiveOrdered(),
        ), static fn (string $name): bool => $name !== ''));
    }

    /**
     * @return list<string>
     */
    public function getLanguages(): array
    {
        return self::LANGUAGES;
    }

    /**
     * @return array{
     *     courses: list<array<string, mixed>>,
     *     subjects: list<string>,
     *     featuredTeachers: list<array{
     *         id: int,
     *         name: string,
     *         initials: string,
     *         photoUrl: ?string,
     *         avatarTone: int,
     *     }>,
     *     stats: array{
     *         coursesCount: int,
     *         teachersCount: int,
     *         lessonsCount: int,
     *         familiesCount: int,
     *     },
     * }
     */
    public function getHomeData(): array
    {
        $publishedCourses = array_slice(
            $this->getPublishedCourses(),
            0,
            3,
        );

        $featuredTeachers = [];
        foreach ($this->teachers->findVerifiedRecent(3) as $teacher) {
            if ($teacher->getId() === null) {
                continue;
            }
            $featuredTeachers[] = [
                'id' => $teacher->getId(),
                'name' => $this->statsProvider->getTeacherName($teacher),
                'initials' => $this->statsProvider->getTeacherInitials($teacher),
                'photoUrl' => $this->statsProvider->getTeacherPhotoUrl($teacher),
                'avatarTone' => $this->statsProvider->getTeacherAvatarTone($teacher),
            ];
        }

        return [
            'courses' => $publishedCourses,
            'subjects' => $this->getSubjects(),
            'featuredTeachers' => $featuredTeachers,
            'stats' => [
                'coursesCount' => $this->courses->countPublishedByVerifiedTeachers(),
                'teachersCount' => $this->teachers->countVerified(),
                'lessonsCount' => $this->lessons->countPublishedByVerifiedTeachers(),
                'familiesCount' => $this->parents->count([]),
            ],
        ];
    }

    /**
     * Returns ONLY PUBLISHED courses from VERIFIED teachers, filtered and sorted.
     *
     * @return array{
     *     courses: list<array<string, mixed>>,
     *     subjects: list<string>,
     *     levels: list<string>,
     *     languages: list<string>,
     * }
     */
    public function getCatalogue(
        ?string $query = null,
        ?string $subject = null,
        ?string $level = null,
        ?string $language = null,
        ?string $priceFilter = null,
        string $sort = 'popular',
    ): array {
        return [
            'courses' => $this->getPublishedCourses($query, $subject, $level, $language, $priceFilter, $sort),
            'subjects' => $this->getSubjects(),
            'levels' => $this->getLevels(),
            'languages' => $this->getLanguages(),
        ];
    }

    /**
     * Returns a single PUBLISHED course belonging to a VERIFIED teacher for `/courses/{id}`.
     *
     * @return ?array{
     *     course: array<string, mixed>,
     *     teacher: array<string, mixed>,
     *     courseReviews: list<array<string, mixed>>,
     * }
     */
    public function getCourseDetail(int $courseId): ?array
    {
        $course = $this->courses->findOnePublishedByVerifiedTeacher($courseId);
        if (!$course instanceof Course) {
            return null;
        }

        $teacher = $course->getTeacher();
        if (!$teacher instanceof TeacherProfile || $teacher->getId() === null) {
            return null;
        }

        $teacherData = $this->getTeacherProfile($teacher->getId());
        if ($teacherData === null) {
            return null;
        }

        return [
            'course' => $this->statsProvider->formatPublicCourse($course, includeCurriculum: true),
            'teacher' => $teacherData,
            // PLACEHOLDER: Query ReviewRepository once the Review entity exists.
            'courseReviews' => array_map(
                static function (Review $review): array {
                    $parent = $review->getParent();
                    $lastName = trim((string) $parent?->getLastName());

                    return [
                        'rating' => $review->getRating(),
                        'comment' => $review->getComment(),
                        'createdAt' => $review->getCreatedAt()->format('Y-m-d'),
                        'author' => trim((string) $parent?->getFirstName().' '.($lastName !== '' ? mb_substr($lastName, 0, 1).'.' : '')),
                        'role' => 'Parent',
                    ];
                },
                $this->reviews->findApprovedByCourse($course),
            ),
        ];
    }

    /**
     * Public profile + PUBLISHED courses for `/teachers/{id}`.
     * Unverified teachers are not publicly listed.
     *
     * @return ?array<string, mixed>
     */
    public function getTeacherProfile(int $teacherId): ?array
    {
        return $this->statsProvider->getTeacherPublicProfile($teacherId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getPublishedCourses(
        ?string $query = null,
        ?string $subject = null,
        ?string $level = null,
        ?string $language = null,
        ?string $priceFilter = null,
        string $sort = 'popular',
    ): array {
        $subjectId = null;
        $cleanSubject = trim((string) $subject);
        if ($cleanSubject !== '') {
            $subjectId = $this->findSubjectId($cleanSubject);
            if ($subjectId === null) {
                // Unknown subject: show nothing instead of silently ignoring the filter.
                return [];
            }
        }

        $levelIds = [];
        $cleanLevel = trim((string) $level);
        if ($cleanLevel !== '') {
            $levelIds = $this->findLevelIds($cleanLevel);
            if ($levelIds === []) {
                return [];
            }
        }

        $cleanLanguage = trim((string) $language);
        $cleanPrice = trim((string) $priceFilter);

        $courses = $this->courses->searchPublished(
            query: $query,
            subjectId: $subjectId,
            levelIds: $levelIds,
            language: $cleanLanguage !== '' ? $cleanLanguage : null,
            priceFilter: $cleanPrice !== '' ? $cleanPrice : null,
            sort: $sort,
        );

        return array_values(array_map(
            fn (Course $course): array => $this->statsProvider->formatPublicCourse($course),
            $courses,
        ));
    }

    private function findSubjectId(string $name): ?int
    {
        foreach ($this->subjects->findAllOrdered() as $subject) {
            if (strcasecmp((string) $subject->getName(), $name) === 0) {
                return $subject->getId();
            }
        }

        return null;
    }

    /**
     * A level can be given by name, code, cycle value or cycle label.
     *
     * @return list<int>
     */
    private function findLevelIds(string $value): array
    {
        $ids = [];
        foreach ($this->schoolLevels->findAllOrdered() as $schoolLevel) {
            if (
                strcasecmp((string) $schoolLevel->getName(), $value) === 0
                || strcasecmp((string) $schoolLevel->getCode(), $value) === 0
                || strcasecmp($schoolLevel->getCycle()->value, $value) === 0
                || strcasecmp($schoolLevel->getCycle()->label(), $value) === 0
            ) {
                $id = $schoolLevel->getId();
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }
}