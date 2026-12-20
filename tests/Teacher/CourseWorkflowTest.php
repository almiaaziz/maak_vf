<?php

namespace App\Tests\Teacher;

use App\Entity\Course;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\LessonKind;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Service\CourseManager;
use App\Service\CurriculumManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\Registry;

final class CourseWorkflowTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private CourseManager $courseManager;
    private CurriculumManager $curriculumManager;
    private Registry $workflowRegistry;

    /** @var list<User> */
    private array $createdUsers = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->courseManager = $container->get(CourseManager::class);
        $this->curriculumManager = $container->get(CurriculumManager::class);
        $this->workflowRegistry = $container->get(Registry::class);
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

    public function testGuardBlocksIncompleteDraftSubmission(): void
    {
        $teacher = $this->persistVerifiedTeacher();

        $course = (new Course())
            ->setTitle('Incomplete Draft')
            ->setShortDescription('Short')
            ->setDescription(null)
            ->setLanguage('French')
            ->setPriceMinor(0)
            ->setCurrency('TND');

        $this->courseManager->create($teacher, $course, null);

        self::assertFalse($this->courseManager->canSubmitForReview($course));
        $blockers = $this->courseManager->getSubmissionBlockers($course);
        self::assertCount(3, $blockers);

        try {
            $this->courseManager->submitForReview($course);
            self::fail('Expected incomplete draft submission to fail.');
        } catch (\DomainException $exception) {
            self::assertNotEmpty($exception->getMessage());
        }

        self::assertSame(CourseStatus::DRAFT, $course->getStatus());
        self::assertNull($course->getSubmittedAt());
    }

    public function testSubmitForReviewAndModerationTransitions(): void
    {
        $teacher = $this->persistVerifiedTeacher();

        $course = (new Course())
            ->setTitle('Complete Algebra Course')
            ->setShortDescription('Short pitch')
            ->setDescription('Comprehensive algebra lessons and exercises.')
            ->setLanguage('French')
            ->setPriceMinor(25000)
            ->setCurrency('TND');

        $this->courseManager->create($teacher, $course, null);
        $section = $this->curriculumManager->addSection($course, 'Section 1');
        $this->curriculumManager->addLesson($course, $section, 'Lesson 1', null, LessonKind::VIDEO, 360, true);
        $workflow = $this->workflowRegistry->get($course, 'course_moderation');

        // DRAFT -> PENDING_REVIEW
        self::assertTrue($this->courseManager->canSubmitForReview($course));
        $this->courseManager->submitForReview($course);

        self::assertSame(CourseStatus::PENDING_REVIEW, $course->getStatus());
        self::assertNotNull($course->getSubmittedAt());

        // Cannot submit again from PENDING_REVIEW
        self::assertFalse($this->courseManager->canSubmitForReview($course));

        // Simulate moderation request_changes: PENDING_REVIEW -> CHANGES_REQUESTED
        self::assertTrue($workflow->can($course, 'request_changes'));
        $workflow->apply($course, 'request_changes');
        $this->entityManager->flush();
        self::assertSame(CourseStatus::CHANGES_REQUESTED, $course->getStatus());

        // Teacher can resubmit from CHANGES_REQUESTED -> PENDING_REVIEW
        self::assertTrue($this->courseManager->canSubmitForReview($course));
        $this->courseManager->submitForReview($course);
        self::assertSame(CourseStatus::PENDING_REVIEW, $course->getStatus());

        // Moderation approve -> publish -> unpublish -> archive
        $workflow->apply($course, 'approve');
        self::assertSame(CourseStatus::APPROVED, $course->getStatus());

        $workflow->apply($course, 'publish');
        self::assertSame(CourseStatus::PUBLISHED, $course->getStatus());

        $workflow->apply($course, 'unpublish');
        self::assertSame(CourseStatus::UNPUBLISHED, $course->getStatus());

        $this->courseManager->archive($course);
        self::assertSame(CourseStatus::ARCHIVED, $course->getStatus());
        self::assertNotNull($course->getDeletedAt());
        self::assertFalse($this->courseManager->canSubmitForReview($course));
    }

    private function persistVerifiedTeacher(): TeacherProfile
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail('workflow_test_'.bin2hex(random_bytes(5)).'@maak.test')
            ->setPassword('hashed_test_'.bin2hex(random_bytes(8)))
            ->setRoles([UserRole::ROLE_TEACHER->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Workflow')
            ->setLastName('Teacher')
            ->setUniversity('University of Tunis El Manar')
            ->setFieldOfStudy('Mathematics')
            ->setAcademicDegree('Master')
            ->setPhone('+216 20 111 222')
            ->setVerificationStatus(VerificationStatus::VERIFIED->value)
            ->setVerifiedAt($now);

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->createdUsers[] = $user;

        return $profile;
    }
}
