<?php

namespace App\DataFixtures;

use App\Entity\AdminProfile;
use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Entity\CourseSection;
use App\Entity\Lesson;
use App\Entity\ParentProfile;
use App\Entity\SchoolLevel;
use App\Entity\Setting;
use App\Entity\Subject;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\LessonKind;
use App\Enum\SchoolCycle;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Service\CourseResourceStorage;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Local development/testing demo accounts and courses.
 *
 * SECURITY WARNING: All credentials in this class are DEVELOPMENT-ONLY and must
 * NEVER be used or loaded in production.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoAccountFixtures extends Fixture
{
    // DEVELOPMENT-ONLY passwords for local testing (never valid in production).
    public const DEV_ONLY_VERIFIED_TEACHER_EMAIL = 'teacher.verified@maak.local';
    public const DEV_ONLY_VERIFIED_TEACHER_PASSWORD = 'DevOnly!TeacherVerified123';

    public const DEV_ONLY_YASSINE_EMAIL = 'yassine.trabelsi@maak.local';
    public const DEV_ONLY_YASSINE_PASSWORD = 'DevOnly!TeacherYassine123';

    public const DEV_ONLY_INES_EMAIL = 'ines.mansour@maak.local';
    public const DEV_ONLY_INES_PASSWORD = 'DevOnly!TeacherInes123';

    public const DEV_ONLY_UNVERIFIED_TEACHER_EMAIL = 'teacher.unverified@maak.local';
    public const DEV_ONLY_UNVERIFIED_TEACHER_PASSWORD = 'DevOnly!TeacherUnverified123';

    public const DEV_ONLY_PARENT_EMAIL = 'parent.demo@maak.local';
    public const DEV_ONLY_PARENT_PASSWORD = 'DevOnly!ParentDemo123';

    public const DEV_ONLY_ADMIN_EMAIL = 'admin.demo@maak.local';
    public const DEV_ONLY_ADMIN_PASSWORD = 'DevOnly!AdminDemo123';

    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CourseResourceStorage $resourceStorage,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {}

    public function load(ObjectManager $manager): void
    {
        if (!in_array($this->environment, ['dev', 'test'], true)) {
            throw new \LogicException('DemoAccountFixtures can only run in dev or test environments.');
        }

        $now = new \DateTimeImmutable();

        // 3 VERIFIED teachers matching MarketplaceCatalog (Amira + 2 additional verified teachers)
        $amira = $this->findOrCreateTeacherAccount(
            manager: $manager,
            email: self::DEV_ONLY_VERIFIED_TEACHER_EMAIL,
            devOnlyPlainPassword: self::DEV_ONLY_VERIFIED_TEACHER_PASSWORD,
            firstName: 'Amira',
            lastName: 'Ben Salem',
            university: 'University of Tunis El Manar',
            fieldOfStudy: 'Mathematics',
            studyYear: 5,
            academicDegree: "Master's student",
            phone: '+216 20 111 222',
            bio: 'Amira turns challenging maths topics into small, achievable steps. She loves helping learners discover that they can solve more than they think.',
            verificationStatus: VerificationStatus::VERIFIED,
            now: $now,
        );

        $yassine = $this->findOrCreateTeacherAccount(
            manager: $manager,
            email: self::DEV_ONLY_YASSINE_EMAIL,
            devOnlyPlainPassword: self::DEV_ONLY_YASSINE_PASSWORD,
            firstName: 'Yassine',
            lastName: 'Trabelsi',
            university: 'National Engineering School of Tunis',
            fieldOfStudy: 'Physics & Chemistry',
            studyYear: 4,
            academicDegree: 'Engineering student',
            phone: '+216 20 222 333',
            bio: 'Yassine connects science to everyday life through clear explanations and practical examples.',
            verificationStatus: VerificationStatus::VERIFIED,
            now: $now,
        );

        $ines = $this->findOrCreateTeacherAccount(
            manager: $manager,
            email: self::DEV_ONLY_INES_EMAIL,
            devOnlyPlainPassword: self::DEV_ONLY_INES_PASSWORD,
            firstName: 'Inès',
            lastName: 'Mansour',
            university: 'University of Carthage',
            fieldOfStudy: 'Languages',
            studyYear: 5,
            academicDegree: "Master's student",
            phone: '+216 20 444 555',
            bio: 'Inès makes language learning welcoming, practical and enjoyable for young learners.',
            verificationStatus: VerificationStatus::VERIFIED,
            now: $now,
        );

        // Unverified teacher: intentionally NO courses
        $this->findOrCreateTeacherAccount(
            manager: $manager,
            email: self::DEV_ONLY_UNVERIFIED_TEACHER_EMAIL,
            devOnlyPlainPassword: self::DEV_ONLY_UNVERIFIED_TEACHER_PASSWORD,
            firstName: 'Karim',
            lastName: 'Jaziri',
            university: 'University of Sfax',
            fieldOfStudy: 'Physics',
            studyYear: 3,
            academicDegree: "Bachelor's degree",
            phone: '+216 20 333 444',
            bio: 'Development-only demo account for an unverified teacher.',
            verificationStatus: VerificationStatus::NOT_SUBMITTED,
            now: $now,
        );

        $this->findOrCreateParentAccount(
            manager: $manager,
            email: self::DEV_ONLY_PARENT_EMAIL,
            devOnlyPlainPassword: self::DEV_ONLY_PARENT_PASSWORD,
            firstName: 'Sonia',
            lastName: 'Ben Ali',
            phone: '+216 20 555 666',
            address: '12 Avenue Habib Bourguiba, Tunis',
            now: $now,
        );

        $adminProfile = $this->findOrCreateAdminAccount(
            manager: $manager,
            email: self::DEV_ONLY_ADMIN_EMAIL,
            devOnlyPlainPassword: self::DEV_ONLY_ADMIN_PASSWORD,
            displayName: 'MAAK Admin',
            isSuperAdmin: true,
            now: $now,
        );

        $subjects = $this->seedSubjects($manager);
        $schoolLevels = $this->seedSchoolLevels($manager);
        $this->seedSettings($manager, $now);

        // Amira (teacher.verified@maak.local): one course in each workflow state + 2 PUBLISHED courses
        $this->seedTeacherWorkflowCourses($manager, $amira, $adminProfile, $subjects, $schoolLevels, $now);

        // Other verified teachers: remaining 4 MarketplaceCatalog courses as PUBLISHED (6 published total)
        $this->seedOtherTeachersPublishedCourses($manager, $yassine, $ines, $adminProfile, $subjects, $schoolLevels, $now);

        $manager->flush();
    }

    /**
     * @return array<string, Subject>
     */
    private function seedSubjects(ObjectManager $manager): array
    {
        $names = [
            'Mathematics',
            'Physics',
            'Chemistry',
            'Biology',
            'English',
            'French',
            'Arabic',
            'Computer Science',
        ];

        $repo = $manager->getRepository(Subject::class);
        $map = [];

        foreach ($names as $index => $name) {
            $subject = $repo->findOneBy(['name' => $name]);
            if (!$subject instanceof Subject) {
                $subject = (new Subject())
                    ->setName($name)
                    ->setPosition($index + 1)
                    ->setIsActive(true);
                $manager->persist($subject);
            }
            $map[$name] = $subject;
        }

        return $map;
    }

    private function seedSettings(ObjectManager $manager, \DateTimeImmutable $now): void
    {
        $defaults = [
            'platform_name' => 'MAAK',
            'support_email' => 'hello@maak.tn',
            'default_currency' => 'TND',
            'max_students_per_parent' => '3',
            'commission_rate_percent' => '15',
            'maintenance_mode' => 'false',
        ];

        $repo = $manager->getRepository(Setting::class);
        foreach ($defaults as $key => $value) {
            if ($repo->findOneBy(['key' => $key]) instanceof Setting) {
                continue;
            }

            $setting = (new Setting())
                ->setKey($key)
                ->updateValue($value, null, $now);
            $manager->persist($setting);
        }
    }

    /**
     * @return array<string, SchoolLevel>
     */
    private function seedSchoolLevels(ObjectManager $manager): array
    {
        $specs = [
            [
                'code' => 'PRIMARY_1_6',
                'name' => 'Primary (Grades 1-6)',
                'cycle' => SchoolCycle::PRIMARY,
                'position' => 1,
            ],
            [
                'code' => 'MIDDLE_7_9',
                'name' => 'Middle school (Grades 7-9)',
                'cycle' => SchoolCycle::PREPARATORY,
                'position' => 2,
            ],
        ];

        $repo = $manager->getRepository(SchoolLevel::class);
        $map = [];

        foreach ($specs as $spec) {
            $level = $repo->findOneBy(['code' => $spec['code']]);
            if (!$level instanceof SchoolLevel) {
                $level = (new SchoolLevel())
                    ->setCode($spec['code'])
                    ->setName($spec['name'])
                    ->setCycle($spec['cycle'])
                    ->setPosition($spec['position'])
                    ->setIsActive(true);
                $manager->persist($level);
            }
            $map[$spec['code']] = $level;
        }

        return $map;
    }

    /**
     * @param array<string, Subject> $subjects
     * @param array<string, SchoolLevel> $schoolLevels
     */
    private function seedTeacherWorkflowCourses(
        ObjectManager $manager,
        TeacherProfile $amira,
        AdminProfile $adminProfile,
        array $subjects,
        array $schoolLevels,
        \DateTimeImmutable $now,
    ): void {
        $primary = $schoolLevels['PRIMARY_1_6'];
        $middle = $schoolLevels['MIDDLE_7_9'];
        $math = $subjects['Mathematics'];

        // 1. DRAFT empty (no sections, no lessons — shows in "Needs attention" card)
        $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$primary],
            title: 'Mental Math & Number Sense (Blank Draft)',
            shortDescription: 'Quick mental calculation tricks for primary learners.',
            description: 'Work-in-progress draft ready for curriculum structure and recorded exercises.',
            language: 'Arabic',
            priceMinor: 15000,
            status: CourseStatus::DRAFT,
            objectives: ['Build fast mental addition and multiplication habits'],
            prerequisites: ['Basic counting up to 100'],
            sectionsSpec: [],
            now: $now,
        );

        // 2. DRAFT with content (2 sections, 4 lessons — ready for Submit for review)
        $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$middle],
            title: 'Linear Equations & Functions Workshop',
            shortDescription: 'Master first-degree equations, graphs, and real-world word problems.',
            description: 'Guided video walk-throughs and printable problem sheets designed to make linear functions intuitive.',
            language: 'French',
            priceMinor: 24000,
            status: CourseStatus::DRAFT,
            objectives: [
                'Solve first-degree equations with confidence',
                'Plot slopes and intercepts accurately',
            ],
            prerequisites: ['Signed numbers and basic algebraic notation'],
            sectionsSpec: [
                [
                    'title' => 'Equations from scratch',
                    'lessons' => [
                        ['title' => 'What an equation really means', 'kind' => LessonKind::VIDEO, 'duration' => 420, 'preview' => true],
                        ['title' => 'Balancing both sides practice sheet', 'kind' => LessonKind::DOCUMENT, 'duration' => 300, 'preview' => false],
                    ],
                ],
                [
                    'title' => 'Graphing & exam word problems',
                    'lessons' => [
                        ['title' => 'Understanding slope and y-intercept', 'kind' => LessonKind::VIDEO, 'duration' => 680, 'preview' => false],
                        ['title' => 'Solved exam word problems', 'kind' => LessonKind::VIDEO, 'duration' => 750, 'preview' => false],
                    ],
                ],
            ],
            now: $now,
        );

        // 3. PENDING_REVIEW (submitted, 2 sections, 4 lessons)
        $trigCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$middle],
            title: 'Trigonometry Bootcamp for Exam Prep',
            shortDescription: 'Master sine, cosine, and tangent with clear visual triangles.',
            description: 'Focused exam preparation covering right-triangle ratios, core identities, and timed revision exercises.',
            language: 'French',
            priceMinor: 30000,
            status: CourseStatus::PENDING_REVIEW,
            objectives: [
                'Apply sine, cosine, and tangent ratios accurately',
                'Solve right-triangle exam problems step by step',
            ],
            prerequisites: ['Pythagorean theorem and triangle angles'],
            sectionsSpec: [
                [
                    'title' => 'Right triangle foundations',
                    'lessons' => [
                        ['title' => 'Opposite, adjacent & hypotenuse', 'kind' => LessonKind::VIDEO, 'duration' => 390, 'preview' => true],
                        ['title' => 'Sine, cosine, tangent summary card', 'kind' => LessonKind::DOCUMENT, 'duration' => 240, 'preview' => false],
                    ],
                ],
                [
                    'title' => 'Trigonometric problem solving',
                    'lessons' => [
                        ['title' => 'Finding missing sides & angles', 'kind' => LessonKind::VIDEO, 'duration' => 610, 'preview' => false],
                        ['title' => 'Mock exam drill set', 'kind' => LessonKind::DOCUMENT, 'duration' => 480, 'preview' => false],
                    ],
                ],
            ],
            now: $now,
            submittedAt: $now->modify('-2 days'),
        );
        $this->seedModerationEventsIfEmpty($trigCourse, [
            [CourseStatus::DRAFT, CourseStatus::PENDING_REVIEW, 'submit_for_review', null, null, $now->modify('-6 days')],
            [CourseStatus::PENDING_REVIEW, CourseStatus::CHANGES_REQUESTED, 'request_changes', 'Please include a mock exam drill PDF in section 2 and enable a free preview lesson.', $adminProfile, $now->modify('-4 days')],
            [CourseStatus::CHANGES_REQUESTED, CourseStatus::PENDING_REVIEW, 'resubmit_for_review', null, null, $now->modify('-2 days')],
        ]);

        // 4. CHANGES_REQUESTED (appears in "Needs attention")
        $probCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$primary, $middle],
            title: 'Probability & Counting Basics',
            shortDescription: 'Understand tree diagrams, outcomes, and chance step by step.',
            description: 'Introductory probability lessons with visual examples and practice drills for primary and middle school (Grades 1-9) students.',
            language: 'French',
            priceMinor: 22000,
            status: CourseStatus::CHANGES_REQUESTED,
            objectives: [
                'Draw clear probability tree diagrams',
                'Calculate simple and combined event probabilities',
            ],
            prerequisites: ['Fractions, decimals, and percentages'],
            sectionsSpec: [
                [
                    'title' => 'Experiments & events',
                    'lessons' => [
                        ['title' => 'Sample spaces explained visually', 'kind' => LessonKind::VIDEO, 'duration' => 450, 'preview' => true],
                        ['title' => 'Tree diagram exercises', 'kind' => LessonKind::DOCUMENT, 'duration' => 360, 'preview' => false],
                    ],
                ],
                [
                    'title' => 'Working with probabilities',
                    'lessons' => [
                        ['title' => 'Adding and multiplying branches', 'kind' => LessonKind::VIDEO, 'duration' => 590, 'preview' => false],
                        ['title' => 'Past paper probability walkthrough', 'kind' => LessonKind::VIDEO, 'duration' => 720, 'preview' => false],
                    ],
                ],
            ],
            now: $now,
            submittedAt: $now->modify('-5 days'),
        );
        $this->seedModerationEventsIfEmpty($probCourse, [
            [CourseStatus::DRAFT, CourseStatus::PENDING_REVIEW, 'submit_for_review', null, null, $now->modify('-5 days')],
            [CourseStatus::PENDING_REVIEW, CourseStatus::CHANGES_REQUESTED, 'request_changes', 'Add clear worked tree-diagram answers to the PDF sheet before publishing.', $adminProfile, $now->modify('-3 days')],
        ]);

        // 5 & 6. Two PUBLISHED courses (matching Amira's MarketplaceCatalog entries)
        $algebraCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$middle],
            title: 'Algebra Essentials: From Basics to Confidence',
            shortDescription: 'Make equations feel simple with clear explanations, guided exercises and exam-ready practice.',
            description: 'Step-by-step algebra lessons helping learners simplify expressions, factor polynomials, and solve exam equations with confidence.',
            language: 'French',
            priceMinor: 25000,
            status: CourseStatus::PUBLISHED,
            objectives: [
                'Understand algebraic equations step by step',
                'Solve problems with confidence',
                'Prepare for school exams with guided practice',
            ],
            prerequisites: [
                'Basic arithmetic (addition, subtraction, multiplication, division)',
                'Familiarity with fractions and whole numbers',
            ],
            sectionsSpec: $this->catalogStyleSections('Algebra'),
            now: $now,
            submittedAt: $now->modify('-14 days'),
            publishedAt: $now->modify('-12 days'),
        );
        $this->seedPublishedHistoryIfEmpty($algebraCourse, $adminProfile, $now->modify('-14 days'), $now->modify('-12 days'));

        $geometryCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$primary, $middle],
            title: 'Geometry Workshop: Shapes & Proofs',
            shortDescription: 'A visual route to geometry concepts, formulas and problem solving.',
            description: 'Clear visual proofs, angle rules, and area/perimeter workshops designed to build spatial reasoning.',
            language: 'Arabic',
            priceMinor: 15000,
            status: CourseStatus::PUBLISHED,
            objectives: [
                'Recognize geometric relationships',
                'Use area and perimeter formulas',
                'Solve visual problems',
            ],
            prerequisites: [
                'Counting, measuring length, and identifying basic shapes',
                'A ruler and notebook for drawing exercises',
            ],
            sectionsSpec: $this->catalogStyleSections('Geometry'),
            now: $now,
            submittedAt: $now->modify('-10 days'),
            publishedAt: $now->modify('-8 days'),
        );
        $this->seedPublishedHistoryIfEmpty($geometryCourse, $adminProfile, $now->modify('-10 days'), $now->modify('-8 days'));

        // 7. ARCHIVED course (soft-deleted + ARCHIVED status)
        $this->createCourseIfMissing(
            manager: $manager,
            teacher: $amira,
            subject: $math,
            levels: [$primary],
            title: 'Arithmetic Foundations (2024 Edition)',
            shortDescription: 'Older syllabus edition replaced by Geometry Workshop.',
            description: 'Archived 2024 introductory mathematics revision pack.',
            language: 'Arabic',
            priceMinor: 12000,
            status: CourseStatus::ARCHIVED,
            objectives: ['Build fluency with mental arithmetic and fractions'],
            prerequisites: ['Basic whole-number counting'],
            sectionsSpec: [
                [
                    'title' => 'Core arithmetic',
                    'lessons' => [
                        ['title' => 'Multi-digit operations', 'kind' => LessonKind::VIDEO, 'duration' => 480, 'preview' => true],
                        ['title' => 'Printable arithmetic drill pack', 'kind' => LessonKind::DOCUMENT, 'duration' => 300, 'preview' => false],
                    ],
                ],
                [
                    'title' => 'Fractions & revision',
                    'lessons' => [
                        ['title' => 'Comparing fractions', 'kind' => LessonKind::VIDEO, 'duration' => 540, 'preview' => false],
                    ],
                ],
            ],
            now: $now,
            deletedAt: $now->modify('-3 days'),
        );
    }

    /**
     * @param array<string, Subject> $subjects
     * @param array<string, SchoolLevel> $schoolLevels
     */
    private function seedOtherTeachersPublishedCourses(
        ObjectManager $manager,
        TeacherProfile $yassine,
        TeacherProfile $ines,
        AdminProfile $adminProfile,
        array $subjects,
        array $schoolLevels,
        \DateTimeImmutable $now,
    ): void {
        $primary = $schoolLevels['PRIMARY_1_6'];
        $middle = $schoolLevels['MIDDLE_7_9'];

        // Yassine Trabelsi: 2 PUBLISHED MarketplaceCatalog courses
        $physicsCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $yassine,
            subject: $subjects['Physics'],
            levels: [$middle],
            title: 'Physics Made Simple: Motion & Energy',
            shortDescription: 'Explore the ideas behind motion, forces and energy through approachable lessons.',
            description: 'Real-world physics demonstrations, force diagrams, and guided formula applications for middle school (Grades 7-9) learners.',
            language: 'French',
            priceMinor: 35000,
            status: CourseStatus::PUBLISHED,
            objectives: [
                'Explain forces and motion',
                'Apply key physics formulas',
                'Practice with exam-style questions',
            ],
            prerequisites: [
                'Primary (Grades 1-6) mathematics and unit conversions',
                'Basic familiarity with graphs and measurements',
            ],
            sectionsSpec: $this->catalogStyleSections('Motion & Energy'),
            now: $now,
            submittedAt: $now->modify('-18 days'),
            publishedAt: $now->modify('-15 days'),
        );
        $this->seedPublishedHistoryIfEmpty($physicsCourse, $adminProfile, $now->modify('-18 days'), $now->modify('-15 days'));

        $chemCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $yassine,
            subject: $subjects['Chemistry'],
            levels: [$middle],
            title: 'Chemistry Foundations: Matter & Reactions',
            shortDescription: 'Understand atoms, elements and reactions with visual examples and practice.',
            description: 'Build clear intuition for atomic structure, chemical equations, and stoichiometry problems.',
            language: 'Arabic',
            priceMinor: 30000,
            status: CourseStatus::PUBLISHED,
            objectives: [
                'Understand elements and compounds',
                'Balance simple reactions',
                'Practice essential chemistry problems',
            ],
            prerequisites: [
                'Introductory physical science concepts',
                'Comfort with basic ratios and equations',
            ],
            sectionsSpec: $this->catalogStyleSections('Chemistry'),
            now: $now,
            submittedAt: $now->modify('-16 days'),
            publishedAt: $now->modify('-14 days'),
        );
        $this->seedPublishedHistoryIfEmpty($chemCourse, $adminProfile, $now->modify('-16 days'), $now->modify('-14 days'));

        // Inès Mansour: 2 PUBLISHED MarketplaceCatalog courses
        $englishCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $ines,
            subject: $subjects['English'],
            levels: [$primary, $middle],
            title: 'Everyday English for Young Learners',
            shortDescription: 'Build useful vocabulary and speaking confidence one lesson at a time.',
            description: 'Engaging English dialogues, essential grammar patterns, and reading practice tailored for primary and middle school (Grades 1-9) students.',
            language: 'English',
            priceMinor: 20000,
            status: CourseStatus::PUBLISHED,
            objectives: [
                'Use everyday English naturally',
                'Grow vocabulary and grammar skills',
                'Feel ready for class conversations',
            ],
            prerequisites: [
                'Basic reading ability in English',
                'Curiosity to practice short daily dialogues',
            ],
            sectionsSpec: $this->catalogStyleSections('Everyday English'),
            now: $now,
            submittedAt: $now->modify('-11 days'),
            publishedAt: $now->modify('-9 days'),
        );
        $this->seedPublishedHistoryIfEmpty($englishCourse, $adminProfile, $now->modify('-11 days'), $now->modify('-9 days'));

        $frenchCourse = $this->createCourseIfMissing(
            manager: $manager,
            teacher: $ines,
            subject: $subjects['French'],
            levels: [$primary, $middle],
            title: 'French Grammar with Confidence',
            shortDescription: 'Clear French grammar lessons and practical writing exercises.',
            description: 'Master agreement rules, verb tenses, and structured paragraph writing with clear examples.',
            language: 'French',
            priceMinor: 22000,
            status: CourseStatus::PUBLISHED,
            objectives: [
                'Master essential grammar',
                'Write clearer sentences',
                'Practice for assessments',
            ],
            prerequisites: [
                'Primary-level French reading comprehension',
                'Knowledge of basic present-tense verbs',
            ],
            sectionsSpec: $this->catalogStyleSections('French Grammar'),
            now: $now,
            submittedAt: $now->modify('-7 days'),
            publishedAt: $now->modify('-6 days'),
        );
        $this->seedPublishedHistoryIfEmpty($frenchCourse, $adminProfile, $now->modify('-7 days'), $now->modify('-6 days'));
    }

    /**
     * @return list<array{
     *     title: string,
     *     lessons: list<array{title: string, kind: LessonKind, duration: int, preview: bool}>
     * }>
     */
    private function catalogStyleSections(string $topic): array
    {
        return [
            [
                'title' => 'Getting started',
                'lessons' => [
                    ['title' => $topic.': Welcome and course overview', 'kind' => LessonKind::VIDEO, 'duration' => 380, 'preview' => true],
                    ['title' => $topic.': Core foundations', 'kind' => LessonKind::VIDEO, 'duration' => 765, 'preview' => true],
                ],
            ],
            [
                'title' => 'Build your understanding',
                'lessons' => [
                    ['title' => $topic.' practice sheet', 'kind' => LessonKind::DOCUMENT, 'duration' => 300, 'preview' => false],
                    ['title' => 'Worked examples step by step', 'kind' => LessonKind::VIDEO, 'duration' => 930, 'preview' => false],
                ],
            ],
            [
                'title' => 'Ready for exams',
                'lessons' => [
                    ['title' => 'Exam-style revision workbook', 'kind' => LessonKind::DOCUMENT, 'duration' => 600, 'preview' => false],
                ],
            ],
        ];
    }

    /**
     * @param list<SchoolLevel> $levels
     * @param list<string> $objectives
     * @param list<string> $prerequisites
     * @param list<array{
     *     title: string,
     *     lessons: list<array{title: string, kind: LessonKind, duration: int, preview: bool}>
     * }> $sectionsSpec
     */
    private function createCourseIfMissing(
        ObjectManager $manager,
        TeacherProfile $teacher,
        Subject $subject,
        array $levels,
        string $title,
        string $shortDescription,
        string $description,
        string $language,
        int $priceMinor,
        CourseStatus $status,
        array $objectives,
        array $prerequisites,
        array $sectionsSpec,
        \DateTimeImmutable $now,
        ?\DateTimeImmutable $submittedAt = null,
        ?\DateTimeImmutable $publishedAt = null,
        ?\DateTimeImmutable $deletedAt = null,
    ): Course {
        if ($teacher->getId() !== null) {
            $existing = $manager->getRepository(Course::class)->findOneBy([
                'teacher' => $teacher,
                'title' => $title,
            ]);
            if ($existing instanceof Course) {
                if ($existing->getSubject() === null) {
                    $existing->setSubject($subject);
                }
                if ($existing->getLevels()->isEmpty()) {
                    foreach ($levels as $level) {
                        $existing->addLevel($level);
                    }
                }

                return $existing;
            }
        }

        $course = (new Course())
            ->setTeacher($teacher)
            ->setSubject($subject)
            ->setTitle($title)
            ->setShortDescription($shortDescription)
            ->setDescription($description)
            ->setLanguage($language)
            ->setPriceMinor($priceMinor)
            ->setCurrency('TND')
            ->setLearningObjectives($objectives)
            ->setPrerequisites($prerequisites)
            ->setStatus($status)
            ->setSubmittedAt($submittedAt)
            ->setPublishedAt($publishedAt)
            ->setDeletedAt($deletedAt)
            ->setCreatedAt($now);

        foreach ($levels as $level) {
            $course->addLevel($level);
        }

        foreach ($sectionsSpec as $sectionIndex => $sectionData) {
            $section = (new CourseSection())
                ->setTitle($sectionData['title'])
                ->setPosition($sectionIndex + 1)
                ->setCreatedAt($now);

            foreach ($sectionData['lessons'] as $lessonIndex => $lessonData) {
                $lesson = (new Lesson())
                    ->setTitle($lessonData['title'])
                    ->setDescription(sprintf('%s — %s lesson.', $sectionData['title'], strtolower($lessonData['kind']->value)))
                    ->setKind($lessonData['kind'])
                    ->setPosition($lessonIndex + 1)
                    ->setDurationSeconds($lessonData['duration'])
                    ->setIsFreePreview($lessonData['preview'])
                    ->setCreatedAt($now);

                $section->addLesson($lesson);

                if ($lesson->getKind() === LessonKind::DOCUMENT && $lesson->getResources()->isEmpty()) {
                    $this->resourceStorage->createSamplePdfResource($lesson, $title);
                }
            }

            $course->addSection($section);
        }

        $course->calculateDuration();
        $manager->persist($course);

        return $course;
    }

    /**
     * @param list<array{0: CourseStatus, 1: CourseStatus, 2: string, 3: ?string, 4: ?AdminProfile, 5: \DateTimeImmutable}> $specs
     */
    private function seedModerationEventsIfEmpty(Course $course, array $specs): void
    {
        if (!$course->getModerationHistory()->isEmpty()) {
            return;
        }

        foreach ($specs as [$from, $to, $action, $reason, $admin, $createdAt]) {
            CourseModerationEvent::recordEvent(
                course: $course,
                fromStatus: $from,
                toStatus: $to,
                action: $action,
                reason: $reason,
                admin: $admin,
                createdAt: $createdAt,
            );
        }
    }

    private function seedPublishedHistoryIfEmpty(
        Course $course,
        AdminProfile $adminProfile,
        \DateTimeImmutable $submittedAt,
        \DateTimeImmutable $publishedAt,
    ): void {
        $this->seedModerationEventsIfEmpty($course, [
            [CourseStatus::DRAFT, CourseStatus::PENDING_REVIEW, 'submit_for_review', null, null, $submittedAt],
            [CourseStatus::PENDING_REVIEW, CourseStatus::APPROVED, 'approve', 'Approved by course moderation.', $adminProfile, $submittedAt->modify('+1 day')],
            [CourseStatus::APPROVED, CourseStatus::PUBLISHED, 'publish', 'Published to marketplace catalogue.', $adminProfile, $publishedAt],
        ]);
    }

    private function findOrCreateTeacherAccount(
        ObjectManager $manager,
        string $email,
        string $devOnlyPlainPassword,
        string $firstName,
        string $lastName,
        string $university,
        string $fieldOfStudy,
        int $studyYear,
        string $academicDegree,
        string $phone,
        string $bio,
        VerificationStatus $verificationStatus,
        \DateTimeImmutable $now,
    ): TeacherProfile {
        $existingUser = $manager->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($existingUser instanceof User) {
            $existingProfile = $manager->getRepository(TeacherProfile::class)->findOneBy(['user' => $existingUser]);
            if ($existingProfile instanceof TeacherProfile) {
                return $existingProfile;
            }
        }

        $user = $existingUser instanceof User
            ? $existingUser
            : $this->buildActiveUser($email, UserRole::ROLE_TEACHER, $devOnlyPlainPassword, $now);

        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setUniversity($university)
            ->setFieldOfStudy($fieldOfStudy)
            ->setStudyYear($studyYear)
            ->setAcademicDegree($academicDegree)
            ->setPhone($phone)
            ->setBio($bio)
            ->setVerificationStatus($verificationStatus->value);

        if ($verificationStatus === VerificationStatus::VERIFIED) {
            $profile->setVerifiedAt($now);
        }

        if (!$existingUser instanceof User) {
            $manager->persist($user);
        }
        $manager->persist($profile);

        return $profile;
    }

    private function findOrCreateParentAccount(
        ObjectManager $manager,
        string $email,
        string $devOnlyPlainPassword,
        string $firstName,
        string $lastName,
        string $phone,
        string $address,
        \DateTimeImmutable $now,
    ): void {
        if ($manager->getRepository(User::class)->findOneBy(['email' => $email]) instanceof User) {
            return;
        }

        $user = $this->buildActiveUser($email, UserRole::ROLE_PARENT, $devOnlyPlainPassword, $now);

        $profile = (new ParentProfile())
            ->setUser($user)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPhone($phone)
            ->setPreferredLanguage('en')
            ->setMaxStudents(3)
            ->setAddress($address);

        $manager->persist($user);
        $manager->persist($profile);
    }

    private function findOrCreateAdminAccount(
        ObjectManager $manager,
        string $email,
        string $devOnlyPlainPassword,
        string $displayName,
        bool $isSuperAdmin,
        \DateTimeImmutable $now,
    ): AdminProfile {
        $existingUser = $manager->getRepository(User::class)->findOneBy(['email' => $email]);
        if ($existingUser instanceof User) {
            $existingProfile = $manager->getRepository(AdminProfile::class)->findOneBy(['user' => $existingUser]);
            if ($existingProfile instanceof AdminProfile) {
                return $existingProfile;
            }
        }

        $user = $existingUser instanceof User
            ? $existingUser
            : $this->buildActiveUser($email, UserRole::ROLE_ADMIN, $devOnlyPlainPassword, $now);

        $profile = (new AdminProfile())
            ->setUser($user)
            ->setDisplayName($displayName)
            ->setMfaEnabled(false)
            ->setIsSuperAdmin($isSuperAdmin);

        if (!$existingUser instanceof User) {
            $manager->persist($user);
        }
        $manager->persist($profile);

        return $profile;
    }

    private function buildActiveUser(
        string $email,
        UserRole $role,
        string $devOnlyPlainPassword,
        \DateTimeImmutable $now,
    ): User {
        $user = (new User())
            ->setEmail($email)
            ->setRoles([$role->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $user->setPassword($this->passwordHasher->hashPassword($user, $devOnlyPlainPassword));

        return $user;
    }
}
