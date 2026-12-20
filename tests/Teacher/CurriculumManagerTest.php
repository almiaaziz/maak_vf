<?php

namespace App\Tests\Teacher;

use App\Entity\Course;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\LessonKind;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Service\CourseManager;
use App\Service\CurriculumManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CurriculumManagerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private CourseManager $courseManager;
    private CurriculumManager $curriculumManager;

    /** @var list<User> */
    private array $createdUsers = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->courseManager = $container->get(CourseManager::class);
        $this->curriculumManager = $container->get(CurriculumManager::class);
    }

    protected function tearDown(): void
    {
        if ($this->entityManager->isOpen()) {
            foreach ($this->createdUsers as $user) {
                $managed = $this->entityManager->find(User::class, $user->getId());
                if ($managed instanceof User) {
                    $this->entityManager->remove($managed);
                }
            }
            $this->entityManager->flush();
        }

        $this->createdUsers = [];
        parent::tearDown();
    }

    public function testSectionsAndLessonsKeepConsecutivePositionsAndRecalculateDuration(): void
    {
        $teacher = $this->persistVerifiedTeacher();
        $course = $this->createCourse($teacher, 'Curriculum Ordering Course');

        // Add 3 sections -> positions 1, 2, 3
        $s1 = $this->curriculumManager->addSection($course, 'Intro');
        $s2 = $this->curriculumManager->addSection($course, 'Core');
        $s3 = $this->curriculumManager->addSection($course, 'Exams');

        self::assertSame(1, $s1->getPosition());
        self::assertSame(2, $s2->getPosition());
        self::assertSame(3, $s3->getPosition());

        // Move section 3 up -> order becomes s1 (1), s3 (2), s2 (3)
        $this->curriculumManager->moveSection($course, $s3, 'up');
        $tree = $this->curriculumManager->getCurriculumTree($course);
        self::assertSame(['Intro', 'Exams', 'Core'], array_map(static fn ($node) => $node['section']->getTitle(), $tree));
        self::assertSame([1, 2, 3], array_map(static fn ($node) => $node['section']->getPosition(), $tree));

        // Add 3 lessons to s1 and verify consecutive positions & totalDurationSeconds
        $l1 = $this->curriculumManager->addLesson($course, $s1, 'L1', null, LessonKind::VIDEO, 120, false);
        $l2 = $this->curriculumManager->addLesson($course, $s1, 'L2', null, LessonKind::DOCUMENT, 180, true);
        $l3 = $this->curriculumManager->addLesson($course, $s1, 'L3', null, LessonKind::VIDEO, 300, false);

        self::assertSame(1, $l1->getPosition());
        self::assertSame(2, $l2->getPosition());
        self::assertSame(3, $l3->getPosition());
        self::assertSame(600, $course->getTotalDurationSeconds());

        // Move lesson 1 down -> order L2 (1), L1 (2), L3 (3)
        $this->curriculumManager->moveLesson($course, $s1, $l1, 'down');
        $tree = $this->curriculumManager->getCurriculumTree($course);
        self::assertSame(['L2', 'L1', 'L3'], array_map(static fn ($lesson) => $lesson->getTitle(), $tree[0]['lessons']));
        self::assertSame([1, 2, 3], array_map(static fn ($lesson) => $lesson->getPosition(), $tree[0]['lessons']));

        // Toggle free preview on L1
        self::assertTrue($this->curriculumManager->toggleFreePreview($course, $s1, $l1));
        self::assertTrue($l1->isFreePreview());
        self::assertFalse($this->curriculumManager->toggleFreePreview($course, $s1, $l1));
        self::assertFalse($l1->isFreePreview());

        // Edit lesson L2 duration 180 -> 400 updates total course duration (400 + 120 + 300 = 820)
        $this->curriculumManager->editLesson($course, $s1, $l2, 'L2 Edited', 'Updated notes', LessonKind::VIDEO, 400, false);
        self::assertSame(820, $course->getTotalDurationSeconds());

        // Delete middle lesson (L1) -> remaining L2 (1), L3 (2); total duration = 700
        $this->curriculumManager->deleteLesson($course, $s1, $l1);
        $tree = $this->curriculumManager->getCurriculumTree($course);
        self::assertSame(['L2 Edited', 'L3'], array_map(static fn ($lesson) => $lesson->getTitle(), $tree[0]['lessons']));
        self::assertSame([1, 2], array_map(static fn ($lesson) => $lesson->getPosition(), $tree[0]['lessons']));
        self::assertSame(700, $course->getTotalDurationSeconds());

        // Delete middle section (Exams, pos 2) -> remaining Intro (1), Core (2)
        $this->curriculumManager->deleteSection($course, $s3);
        $tree = $this->curriculumManager->getCurriculumTree($course);
        self::assertSame(['Intro', 'Core'], array_map(static fn ($node) => $node['section']->getTitle(), $tree));
        self::assertSame([1, 2], array_map(static fn ($node) => $node['section']->getPosition(), $tree));
    }

    public function testCrossCourseOwnershipGuardRejectsMismatchedSection(): void
    {
        $teacher = $this->persistVerifiedTeacher();
        $courseA = $this->createCourse($teacher, 'Course A');
        $courseB = $this->createCourse($teacher, 'Course B');
        $sectionInA = $this->curriculumManager->addSection($courseA, 'Section in A');

        $this->expectException(NotFoundHttpException::class);
        $this->curriculumManager->renameSection($courseB, $sectionInA, 'Tampered');
    }

    private function createCourse(TeacherProfile $teacher, string $title): Course
    {
        $course = (new Course())
            ->setTitle($title)
            ->setShortDescription('Short overview')
            ->setDescription('Detailed overview')
            ->setLanguage('French')
            ->setPriceMinor(20000)
            ->setCurrency('TND');

        $this->courseManager->create($teacher, $course, null);

        return $course;
    }

    private function persistVerifiedTeacher(): TeacherProfile
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail('curriculum_test_'.bin2hex(random_bytes(5)).'@maak.test')
            ->setPassword('hashed_test_'.bin2hex(random_bytes(8)))
            ->setRoles([UserRole::ROLE_TEACHER->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Curriculum')
            ->setLastName('Tester')
            ->setUniversity('University of Sfax')
            ->setFieldOfStudy('Physics')
            ->setAcademicDegree('Master')
            ->setPhone('+216 20 333 444')
            ->setVerificationStatus(VerificationStatus::VERIFIED->value)
            ->setVerifiedAt($now);

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->createdUsers[] = $user;

        return $profile;
    }
}
