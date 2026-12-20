<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\SchoolLevel;
use App\Entity\Subject;
use App\Entity\TeacherProfile;
use App\Repository\CourseRepository;
use App\Repository\LessonRepository;
use App\Repository\ParentProfileRepository;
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
            'courseReviews' => [],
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
        $published = $this->courses->findPublishedByVerifiedTeachers();
        $cleanQuery = trim((string) $query);
        $cleanSubject = trim((string) $subject);
        $cleanLevel = trim((string) $level);

        $filtered = [];
        foreach ($published as $course) {
            if ($cleanSubject !== '') {
                $courseSubjectName = (string) ($course->getSubject()?->getName() ?? '');
                if ($courseSubjectName === '' || strcasecmp($courseSubjectName, $cleanSubject) !== 0) {
                    continue;
                }
            }

            if ($cleanLevel !== '') {
                $levelMatched = false;
                foreach ($course->getLevels() as $courseLevel) {
                    if (
                        strcasecmp((string) $courseLevel->getName(), $cleanLevel) === 0
                        || strcasecmp((string) $courseLevel->getCode(), $cleanLevel) === 0
                        || strcasecmp($courseLevel->getCycle()->value, $cleanLevel) === 0
                        || strcasecmp($courseLevel->getCycle()->label(), $cleanLevel) === 0
                    ) {
                        $levelMatched = true;
                        break;
                    }
                }
                if (!$levelMatched) {
                    continue;
                }
            }

            if ($language && $course->getLanguage() !== $language) {
                continue;
            }

            if ($cleanQuery !== '') {
                $teacher = $course->getTeacher();
                $levelNames = [];
                foreach ($course->getLevels() as $courseLevel) {
                    $levelNames[] = (string) $courseLevel->getName();
                }

                $haystack = implode(' ', [
                    (string) $course->getTitle(),
                    (string) $course->getShortDescription(),
                    (string) $course->getDescription(),
                    (string) $course->getLanguage(),
                    (string) ($course->getSubject()?->getName() ?? ''),
                    implode(' ', $levelNames),
                    $teacher instanceof TeacherProfile ? $this->statsProvider->getTeacherName($teacher) : '',
                    $teacher instanceof TeacherProfile ? (string) $teacher->getFieldOfStudy() : '',
                ]);
                if (stripos($haystack, $cleanQuery) === false) {
                    continue;
                }
            }

            $priceMajor = ($course->getPriceMinor() ?? 0) / (($course->getCurrency() ?? 'TND') === 'TND' ? 1000 : 100);
            if ($priceFilter === 'free' && $priceMajor > 0.0) {
                continue;
            }
            if ($priceFilter === 'under20' && $priceMajor > 20.0) {
                continue;
            }
            if ($priceFilter === '20to50' && ($priceMajor < 20.0 || $priceMajor > 50.0)) {
                continue;
            }
            if ($priceFilter === 'over50' && $priceMajor < 50.0) {
                continue;
            }

            $filtered[] = $this->statsProvider->formatPublicCourse($course);
        }

        usort($filtered, static function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'rating' => (($b['rating'] ?? -1) <=> ($a['rating'] ?? -1)) ?: ($b['id'] <=> $a['id']),
                'price_asc' => ($a['priceMinor'] <=> $b['priceMinor']) ?: ($b['id'] <=> $a['id']),
                default => ($b['publishedTimestamp'] <=> $a['publishedTimestamp']) ?: ($b['id'] <=> $a['id']),
            };
        });

        return $filtered;
    }
}
