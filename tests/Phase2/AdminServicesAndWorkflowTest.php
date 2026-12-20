<?php

namespace App\Tests\Phase2;

use App\Entity\AdminProfile;
use App\Entity\AuditLog;
use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Entity\CourseSection;
use App\Entity\Lesson;
use App\Entity\Setting;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\LessonKind;
use App\Enum\SchoolCycle;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Repository\AuditLogRepository;
use App\Service\AdminCourseModerationService;
use App\Service\AdminSettingsService;
use App\Service\AdminTaxonomyService;
use App\Service\AdminTeacherVerificationService;
use App\Service\AdminUserManagementService;
use App\Service\CourseManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminServicesAndWorkflowTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private UserPasswordHasherInterface $passwordHasher;
    private AdminTeacherVerificationService $verificationService;
    private AdminCourseModerationService $moderationService;
    private AdminUserManagementService $userManagementService;
    private AdminTaxonomyService $taxonomyService;
    private AdminSettingsService $settingsService;
    private CourseManager $courseManager;
    private AuditLogRepository $auditLogs;

    protected function setUp(): void
    {
        parent::setUp();

        self::bootKernel();
        $container = static::getContainer();

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->passwordHasher = $container->get(UserPasswordHasherInterface::class);
        $this->verificationService = $container->get(AdminTeacherVerificationService::class);
        $this->moderationService = $container->get(AdminCourseModerationService::class);
        $this->userManagementService = $container->get(AdminUserManagementService::class);
        $this->taxonomyService = $container->get(AdminTaxonomyService::class);
        $this->settingsService = $container->get(AdminSettingsService::class);
        $this->courseManager = $container->get(CourseManager::class);
        $this->auditLogs = $container->get(AuditLogRepository::class);

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            'TRUNCATE TABLE audit_log, course_moderation_event, lesson, course_section, course_school_level, course, subject, school_level, setting, admin_profile, teacher_profile, parent_profile, "user" RESTART IDENTITY CASCADE'
        );
        $this->entityManager->clear();
    }

    public function testLastSuperAdminAndSelfAreProtectedAcrossSuspendDeleteAndDemote(): void
    {
        $soleSuperAdmin = $this->createAdmin('sole.super@test.local', 'Sole Super', true);
        $otherSuperAdmin = $this->createAdmin('second.super@test.local', 'Second Super', true);
        $this->entityManager->flush();

        // While two super admins exist, soleSuperAdmin can suspend otherSuperAdmin
        $newStatus = $this->userManagementService->toggleStatus($otherSuperAdmin, $soleSuperAdmin);
        self::assertSame(AccountStatus::STATUS_SUSPENDED->value, $newStatus);

        // Now soleSuperAdmin is the last active super admin: cannot be suspended/deleted even by another acting admin
        $regularAdmin = $this->createAdmin('regular.admin@test.local', 'Regular Admin', false);
        $this->entityManager->flush();

        try {
            $this->userManagementService->toggleStatus($soleSuperAdmin, $regularAdmin);
            self::fail('Expected DomainException when suspending last active super admin.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('last active super administrator', $exception->getMessage());
        }

        try {
            $this->userManagementService->softDelete($soleSuperAdmin, $regularAdmin);
            self::fail('Expected DomainException when deleting last active super admin.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('last active super administrator', $exception->getMessage());
        }

        try {
            $this->userManagementService->updateUser($soleSuperAdmin, [
                'firstName' => 'Sole',
                'lastName' => 'Super',
                'email' => 'sole.super@test.local',
                'role' => UserRole::ROLE_ADMIN->value,
                'isSuperAdmin' => false,
                'temporaryPassword' => '',
            ], $regularAdmin);
            self::fail('Expected DomainException when demoting last active super admin.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('last active super administrator', $exception->getMessage());
        }

        // Acting admin cannot suspend or delete themselves either
        try {
            $this->userManagementService->toggleStatus($regularAdmin, $regularAdmin);
            self::fail('Expected DomainException on self-suspend.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('your own account', $exception->getMessage());
        }

        try {
            $this->userManagementService->softDelete($regularAdmin, $regularAdmin);
            self::fail('Expected DomainException on self-delete.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('your own account', $exception->getMessage());
        }

        $logs = $this->auditLogs->findBy(['action' => 'USER_SUSPENDED']);
        self::assertCount(1, $logs);
    }

    public function testCourseModerationRejectArchivesCourseAndRecordsHistoryAndAudit(): void
    {
        $admin = $this->createAdmin('moderator@test.local', 'Moderator', true);
        $teacher = $this->createTeacher('teacher@test.local', VerificationStatus::VERIFIED);

        $now = new \DateTimeImmutable();
        $course = (new Course())
            ->setTeacher($teacher)
            ->setTitle('Physics Prep')
            ->setShortDescription('Forces and motion')
            ->setDescription('Comprehensive guide to Newton laws.')
            ->setLanguage('French')
            ->setPriceMinor(30000)
            ->setCurrency('TND')
            ->setLearningObjectives(['Explain inertia'])
            ->setStatus(CourseStatus::DRAFT)
            ->setCreatedAt($now);

        $section = (new CourseSection())->setTitle('Mechanics')->setPosition(1)->setCreatedAt($now);
        $lesson = (new Lesson())->setTitle('Intro')->setKind(LessonKind::VIDEO)->setPosition(1)->setDurationSeconds(420)->setCreatedAt($now);
        $section->addLesson($lesson);
        $course->addSection($section);
        $course->calculateDuration();

        $this->entityManager->persist($course);
        $this->entityManager->flush();

        // Teacher submits via workflow
        $this->courseManager->submitForReview($course);
        self::assertSame(CourseStatus::PENDING_REVIEW, $course->getStatus());

        // Admin requests changes -> reason exposed via CourseManager::getLastChangesRequestedReason()
        $this->moderationService->requestChanges($course, $admin, 'Add a PDF summary sheet.');
        self::assertSame(CourseStatus::CHANGES_REQUESTED, $course->getStatus());
        self::assertSame('Add a PDF summary sheet.', $this->courseManager->getLastChangesRequestedReason($course));

        // Teacher resubmits and admin rejects
        $this->courseManager->submitForReview($course);
        $this->moderationService->reject($course, $admin, 'Contains third-party copyrighted slides.');
        self::assertSame(CourseStatus::ARCHIVED, $course->getStatus());

        $history = $this->courseManager->getModerationHistory($course);
        self::assertCount(4, $history);
        self::assertSame('reject', $history[0]->getAction());
        self::assertSame('Contains third-party copyrighted slides.', $history[0]->getReason());

        $auditActions = array_map(
            static fn (AuditLog $log): string => $log->getAction(),
            $this->auditLogs->findAll(),
        );
        self::assertContains('COURSE_REQUEST_CHANGES', $auditActions);
        self::assertContains('COURSE_REJECT', $auditActions);
    }

    public function testVerificationTaxonomyAndSettingsWriteAuditLogs(): void
    {
        $admin = $this->createAdmin('ops.admin@test.local', 'Ops Admin', true);
        $teacher = $this->createTeacher('pending.teacher@test.local', VerificationStatus::PENDING);
        $this->entityManager->flush();

        // Verification approve & audit
        $this->verificationService->approve($teacher, $admin);
        self::assertSame(VerificationStatus::VERIFIED->value, $teacher->getVerificationStatus());

        // Taxonomy CRUD + reorder & audit
        $math = $this->taxonomyService->addSubject('Mathematics');
        $physics = $this->taxonomyService->addSubject('Physics');
        $this->taxonomyService->moveSubject($physics, 'up');
        $this->taxonomyService->toggleSubject($math);
        $level = $this->taxonomyService->addSchoolLevel('Primary (Grades 1-6)', 'PRIMARY_1_6', SchoolCycle::PRIMARY->value);
        self::assertFalse($math->isActive());
        self::assertSame(1, $physics->getPosition());
        self::assertSame(SchoolCycle::PRIMARY, $level->getCycle());

        // Settings seed, update, create & audit
        $this->settingsService->listAll();
        $changes = $this->settingsService->saveSubmitted(
            ['platform_name' => 'MAAK Tunisia'],
            'payout_minimum_tnd',
            '50',
            $admin,
        );
        self::assertSame(2, $changes);

        $savedCustom = $this->entityManager->getRepository(Setting::class)->findOneBy(['key' => 'payout_minimum_tnd']);
        self::assertInstanceOf(Setting::class, $savedCustom);
        self::assertSame('50', $savedCustom->getValue());

        $actions = array_map(
            static fn (AuditLog $log): string => $log->getAction(),
            $this->auditLogs->findAll(),
        );

        foreach ([
            'TEACHER_VERIFIED',
            'SUBJECT_CREATED',
            'SUBJECT_REORDERED',
            'SUBJECT_DEACTIVATED',
            'SCHOOL_LEVEL_CREATED',
            'SETTING_UPDATED',
            'SETTING_CREATED',
        ] as $expectedAction) {
            self::assertContains($expectedAction, $actions);
        }
    }

    private function createAdmin(string $email, string $displayName, bool $isSuperAdmin): User
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail($email)
            ->setRoles([UserRole::ROLE_ADMIN->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);
        $user->setPassword($this->passwordHasher->hashPassword($user, 'AdminPass123!'));

        $profile = (new AdminProfile())
            ->setUser($user)
            ->setDisplayName($displayName)
            ->setMfaEnabled(false)
            ->setIsSuperAdmin($isSuperAdmin);

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);

        return $user;
    }

    private function createTeacher(string $email, VerificationStatus $status): TeacherProfile
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail($email)
            ->setRoles([UserRole::ROLE_TEACHER->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);
        $user->setPassword($this->passwordHasher->hashPassword($user, 'TeacherPass123!'));

        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Test')
            ->setLastName('Teacher')
            ->setUniversity('University of Tunis')
            ->setFieldOfStudy('Physics')
            ->setAcademicDegree("Master's")
            ->setPhone('+216 20 000 111')
            ->setVerificationStatus($status->value);

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);

        return $profile;
    }
}
