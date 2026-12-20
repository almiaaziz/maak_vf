<?php

namespace App\Tests\Phase2;

use App\Entity\AdminProfile;
use App\Entity\AuditLog;
use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Entity\CourseSection;
use App\Entity\Lesson;
use App\Entity\ParentProfile;
use App\Entity\SchoolLevel;
use App\Entity\Subject;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\LessonKind;
use App\Enum\SchoolCycle;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminAccessAndHttpFlowTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private UserPasswordHasherInterface $passwordHasher;

    /** @var list<string> */
    private array $createdProofFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $this->purgeDatabase();
    }

    protected function tearDown(): void
    {
        foreach ($this->createdProofFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->createdProofFiles = [];

        parent::tearDown();
    }

    public function testAnonymousUserIsRedirectedToLoginFromAdminRoutes(): void
    {
        foreach ([
            '/admin/dashboard',
            '/admin/users',
            '/admin/teacher-verification',
            '/admin/courses/pending',
            '/admin/audit-logs',
            '/admin/settings',
        ] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/login');
        }
    }

    public function testTeachersAndParentsReceive403OnAllAdminRoutes(): void
    {
        $teacherUser = $this->createUser('teacher@test.local', UserRole::ROLE_TEACHER);
        $this->createTeacherProfile($teacherUser, 'Amira', 'Ben Salem', VerificationStatus::VERIFIED);

        $parentUser = $this->createUser('parent@test.local', UserRole::ROLE_PARENT);
        $this->createParentProfile($parentUser, 'Sonia', 'Ben Ali');

        $this->entityManager->flush();

        $adminGetPaths = [
            '/admin/dashboard',
            '/admin/users',
            '/admin/users/new',
            '/admin/teacher-verification',
            '/admin/courses',
            '/admin/courses/pending',
            '/admin/subjects',
            '/admin/school-levels',
            '/admin/audit-logs',
            '/admin/settings',
        ];

        foreach ([$teacherUser, $parentUser] as $nonAdmin) {
            $this->client->loginUser($nonAdmin);
            foreach ($adminGetPaths as $path) {
                $this->client->request('GET', $path);
                self::assertResponseStatusCodeSame(
                    Response::HTTP_FORBIDDEN,
                    sprintf('Expected 403 on %s for roles [%s].', $path, implode(', ', $nonAdmin->getRoles())),
                );
            }
        }
    }

    public function testAdminCanApproveAndRejectTeacherVerificationAndTeacherSeesResult(): void
    {
        $admin = $this->createUser('admin@test.local', UserRole::ROLE_ADMIN);
        $this->createAdminProfile($admin, 'MAAK Admin', true);

        $teacherToApprove = $this->createUser('approve.teacher@test.local', UserRole::ROLE_TEACHER);
        $approveProfile = $this->createTeacherProfile($teacherToApprove, 'Yassine', 'Trabelsi', VerificationStatus::PENDING);
        $approveProofKey = $this->createDummyProofFile('approve_proof');
        $approveProfile->setVerificationProofKey($approveProofKey);

        $teacherToReject = $this->createUser('reject.teacher@test.local', UserRole::ROLE_TEACHER);
        $rejectProfile = $this->createTeacherProfile($teacherToReject, 'Karim', 'Jaziri', VerificationStatus::PENDING);
        $rejectProofKey = $this->createDummyProofFile('reject_proof');
        $rejectProfile->setVerificationProofKey($rejectProofKey);

        $this->entityManager->flush();

        $this->client->loginUser($admin);

        // 1. Admin sees both teachers in pending queue
        $crawler = $this->client->request('GET', '/admin/teacher-verification');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Yassine Trabelsi');
        self::assertSelectorTextContains('body', 'Karim Jaziri');

        // 2. Admin can download/view the proof via admin-only endpoint; non-admin gets 403
        $this->client->request('GET', '/admin/teacher-verification/'.$approveProfile->getId().'/proof');
        self::assertResponseIsSuccessful();

        $this->client->loginUser($teacherToApprove);
        $this->client->request('GET', '/admin/teacher-verification/'.$approveProfile->getId().'/proof');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Admin approves first teacher
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/teacher-verification/'.$approveProfile->getId());
        self::assertResponseIsSuccessful();

        $approveForm = $crawler->selectButton('Approve teacher ✓')->form();
        $this->client->submit($approveForm);
        self::assertResponseRedirects('/admin/teacher-verification');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'approved and verified');

        $this->entityManager->clear();
        $reloadedApprove = $this->entityManager->getRepository(TeacherProfile::class)->find($approveProfile->getId());
        self::assertInstanceOf(TeacherProfile::class, $reloadedApprove);
        self::assertSame(VerificationStatus::VERIFIED->value, $reloadedApprove->getVerificationStatus());
        self::assertSame($admin->getId(), $reloadedApprove->getVerifiedBy());
        self::assertNotNull($reloadedApprove->getVerifiedAt());

        // 4. Admin rejects second teacher with a reason
        $crawler = $this->client->request('GET', '/admin/teacher-verification/'.$rejectProfile->getId());
        self::assertResponseIsSuccessful();

        $rejectForm = $crawler->selectButton('Reject verification')->form([
            'teacher_verification_rejection[rejectionReason]' => 'Student ID card date is blurry. Upload a clearer scan.',
        ]);
        $this->client->submit($rejectForm);
        self::assertResponseRedirects('/admin/teacher-verification');

        $this->entityManager->clear();
        $reloadedReject = $this->entityManager->getRepository(TeacherProfile::class)->find($rejectProfile->getId());
        self::assertInstanceOf(TeacherProfile::class, $reloadedReject);
        self::assertSame(VerificationStatus::REJECTED->value, $reloadedReject->getVerificationStatus());
        self::assertSame('Student ID card date is blurry. Upload a clearer scan.', $reloadedReject->getRejectionReason());

        // 5. Rejected teacher sees VERIFIED/REJECTED status & reason on /teacher/verification
        $reloadedRejectUser = $this->entityManager->getRepository(User::class)->find($teacherToReject->getId());
        self::assertInstanceOf(User::class, $reloadedRejectUser);
        $this->client->loginUser($reloadedRejectUser);
        $this->client->request('GET', '/teacher/verification');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Student ID card date is blurry. Upload a clearer scan.');

        // 6. Audit logs written for both verification decisions
        $auditActions = array_map(
            static fn (AuditLog $log): string => $log->getAction(),
            $this->entityManager->getRepository(AuditLog::class)->findAll(),
        );
        self::assertContains('TEACHER_VERIFIED', $auditActions);
        self::assertContains('TEACHER_VERIFICATION_REJECTED', $auditActions);
    }

    public function testCourseModerationWorkflowHistoryAndTeacherVisibility(): void
    {
        $admin = $this->createUser('admin@test.local', UserRole::ROLE_ADMIN);
        $this->createAdminProfile($admin, 'Moderation Admin', true);

        $teacherUser = $this->createUser('teacher@test.local', UserRole::ROLE_TEACHER);
        $teacherProfile = $this->createTeacherProfile($teacherUser, 'Amira', 'Ben Salem', VerificationStatus::VERIFIED);

        $subject = (new Subject())->setName('Mathematics')->setPosition(1)->setIsActive(true);
        $level = (new SchoolLevel())->setCode('MIDDLE_7_9')->setName('Middle school (Grades 7-9)')->setCycle(SchoolCycle::PREPARATORY)->setPosition(1)->setIsActive(true);
        $this->entityManager->persist($subject);
        $this->entityManager->persist($level);

        $course = $this->createCourseWithCurriculum($teacherProfile, $subject, $level, 'Trigonometry Bootcamp', CourseStatus::PENDING_REVIEW);
        $this->entityManager->flush();

        $this->client->loginUser($admin);

        // Queue lists PENDING_REVIEW course
        $this->client->request('GET', '/admin/courses/pending');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Trigonometry Bootcamp');

        // Request changes (with reason) -> CHANGES_REQUESTED
        $crawler = $this->client->request('GET', '/admin/courses/pending/'.$course->getId());
        self::assertResponseIsSuccessful();

        $changesForm = $crawler->selectButton('Request changes')->form([
            'reason' => 'Please add a worked-examples PDF in Section 1.',
        ]);
        $this->client->submit($changesForm);
        self::assertResponseRedirects('/admin/courses/pending');

        $this->entityManager->clear();
        $updatedCourse = $this->entityManager->getRepository(Course::class)->find($course->getId());
        self::assertInstanceOf(Course::class, $updatedCourse);
        self::assertSame(CourseStatus::CHANGES_REQUESTED, $updatedCourse->getStatus());

        // Teacher sees the feedback reason and moderation history on /teacher/courses/{id}/curriculum
        $reloadedTeacher = $this->entityManager->getRepository(User::class)->find($teacherUser->getId());
        self::assertInstanceOf(User::class, $reloadedTeacher);
        $this->client->loginUser($reloadedTeacher);
        $curriculumCrawler = $this->client->request('GET', '/teacher/courses/'.$course->getId().'/curriculum');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Please add a worked-examples PDF in Section 1.');

        // Teacher resubmits for review via curriculum button
        $submitForm = $curriculumCrawler->selectButton('Submit for review →')->form();
        $this->client->submit($submitForm);
        self::assertResponseRedirects('/teacher/courses/'.$course->getId().'/curriculum');

        // Admin approves -> publishes -> unpublishes -> suspends -> restores
        $reloadedAdmin = $this->entityManager->getRepository(User::class)->find($admin->getId());
        self::assertInstanceOf(User::class, $reloadedAdmin);
        $this->client->loginUser($reloadedAdmin);

        $crawler = $this->client->request('GET', '/admin/courses/pending/'.$course->getId());
        $this->client->submit($crawler->selectButton('Approve course ✓')->form());
        self::assertResponseRedirects('/admin/courses/pending/'.$course->getId());

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Publish course ↗')->form());
        self::assertResponseRedirects('/admin/courses/pending/'.$course->getId());

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Suspend course')->form([
            'reason' => 'Temporarily suspended for syllabus review.',
        ]));
        self::assertResponseRedirects('/admin/courses/pending/'.$course->getId());

        $this->entityManager->clear();
        $events = $this->entityManager->getRepository(CourseModerationEvent::class)->findBy(
            ['course' => $course->getId()],
            ['id' => 'ASC'],
        );

        $transitions = array_map(
            static fn (CourseModerationEvent $event): string => sprintf(
                '%s:%s->%s',
                $event->getAction(),
                $event->getFromStatus()->value,
                $event->getToStatus()->value,
            ),
            $events,
        );

        self::assertSame([
            'request_changes:PENDING_REVIEW->CHANGES_REQUESTED',
            'resubmit_for_review:CHANGES_REQUESTED->PENDING_REVIEW',
            'approve:PENDING_REVIEW->APPROVED',
            'publish:APPROVED->PUBLISHED',
            'suspend:PUBLISHED->SUSPENDED',
        ], $transitions);
    }

    public function testSuspendedAndDeletedUsersCannotLogInAndLastSuperAdminIsProtected(): void
    {
        $superAdmin = $this->createUser('superadmin@test.local', UserRole::ROLE_ADMIN, 'AdminPass123!');
        $this->createAdminProfile($superAdmin, 'Sole Super Admin', true);

        $parentUser = $this->createUser('learner.parent@test.local', UserRole::ROLE_PARENT, 'ParentPass123!');
        $this->createParentProfile($parentUser, 'Sonia', 'Ben Ali');

        $deletedUser = $this->createUser('deleted.user@test.local', UserRole::ROLE_PARENT, 'DeletedPass123!', AccountStatus::STATUS_DELETED);
        $deletedUser->setDeletedAt(new \DateTimeImmutable('-1 day'));
        $this->createParentProfile($deletedUser, 'Old', 'Account');

        $this->entityManager->flush();

        // 1. Deleted user cannot log in via /login
        $this->attemptFormLogin('deleted.user@test.local', 'DeletedPass123!');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'deleted');

        // 2. Admin suspends parentUser via /admin/users/{id}/toggle-status
        $this->client->loginUser($superAdmin);
        $crawler = $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();

        $suspendAction = '/admin/users/'.$parentUser->getId().'/toggle-status';
        $suspendForm = $crawler->filter(sprintf('form[action="%s"]', $suspendAction))->form();
        $this->client->submit($suspendForm);
        self::assertResponseRedirects('/admin/users');

        // Verify self / last super admin protections via direct POST
        $selfSuspendToken = $crawler
            ->filter(sprintf('form[action="/admin/users/%d/toggle-status"] input[name="_token"]', $superAdmin->getId()))
            ->attr('value');
        $this->client->request('POST', '/admin/users/'.$superAdmin->getId().'/toggle-status', [
            '_token' => $selfSuspendToken,
        ]);
        self::assertResponseRedirects('/admin/users');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'cannot suspend your own account');

        $selfDeleteToken = $crawler
            ->filter(sprintf('form[action="/admin/users/%d/delete"] input[name="_token"]', $superAdmin->getId()))
            ->attr('value');
        $this->client->request('POST', '/admin/users/'.$superAdmin->getId().'/delete', [
            '_token' => $selfDeleteToken,
        ]);
        self::assertResponseRedirects('/admin/users');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'cannot delete your own account');

        $this->entityManager->clear();
        $reloadedSuperAdmin = $this->entityManager->getRepository(User::class)->find($superAdmin->getId());
        self::assertInstanceOf(User::class, $reloadedSuperAdmin);
        self::assertSame(AccountStatus::STATUS_ACTIVE->value, $reloadedSuperAdmin->getStatus());
        self::assertNull($reloadedSuperAdmin->getDeletedAt());

        // 3. Log out and verify the suspended parentUser is blocked by UserChecker on /login
        $this->client->request('GET', '/logout');
        $this->attemptFormLogin('learner.parent@test.local', 'ParentPass123!');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'suspended');

        // 4. Audit logs page displays written audit entries with filters
        $reloadedAdmin = $this->entityManager->getRepository(User::class)->find($superAdmin->getId());
        self::assertInstanceOf(User::class, $reloadedAdmin);
        $this->client->loginUser($reloadedAdmin);
        $this->client->request('GET', '/admin/audit-logs?action=USER_SUSPENDED');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'USER_SUSPENDED');
        self::assertSelectorTextContains('body', 'User #'.$parentUser->getId());
    }

    private function attemptFormLogin(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Log in')->form([
            'email' => $email,
            'password' => $password,
        ]);
        $this->client->submit($form);
    }

    private function createUser(
        string $email,
        UserRole $role,
        string $plainPassword = 'Password123!',
        AccountStatus $status = AccountStatus::STATUS_ACTIVE,
    ): User {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail($email)
            ->setRoles([$role->value])
            ->setStatus($status->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        $this->entityManager->persist($user);

        return $user;
    }

    private function createAdminProfile(User $user, string $displayName, bool $isSuperAdmin): AdminProfile
    {
        $profile = (new AdminProfile())
            ->setUser($user)
            ->setDisplayName($displayName)
            ->setMfaEnabled(false)
            ->setIsSuperAdmin($isSuperAdmin);

        $this->entityManager->persist($profile);

        return $profile;
    }

    private function createTeacherProfile(
        User $user,
        string $firstName,
        string $lastName,
        VerificationStatus $status,
    ): TeacherProfile {
        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setUniversity('University of Tunis El Manar')
            ->setFieldOfStudy('Mathematics')
            ->setStudyYear(5)
            ->setAcademicDegree("Master's")
            ->setPhone('+216 20 111 222')
            ->setVerificationStatus($status->value);

        if ($status === VerificationStatus::VERIFIED) {
            $profile->setVerifiedAt(new \DateTimeImmutable());
        }

        $this->entityManager->persist($profile);

        return $profile;
    }

    private function createParentProfile(User $user, string $firstName, string $lastName): ParentProfile
    {
        $profile = (new ParentProfile())
            ->setUser($user)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPhone('+216 20 333 444')
            ->setPreferredLanguage('en')
            ->setMaxStudents(3);

        $this->entityManager->persist($profile);

        return $profile;
    }

    private function createCourseWithCurriculum(
        TeacherProfile $teacher,
        Subject $subject,
        SchoolLevel $level,
        string $title,
        CourseStatus $status,
    ): Course {
        $now = new \DateTimeImmutable();
        $course = (new Course())
            ->setTeacher($teacher)
            ->setSubject($subject)
            ->setTitle($title)
            ->setShortDescription('Clear overview for learners.')
            ->setDescription('Detailed course content and worked exercises.')
            ->setLanguage('French')
            ->setPriceMinor(25000)
            ->setCurrency('TND')
            ->setLearningObjectives(['Master the fundamentals'])
            ->setStatus($status)
            ->setSubmittedAt($now)
            ->setCreatedAt($now);

        $course->addLevel($level);

        $section = (new CourseSection())
            ->setTitle('Section 1')
            ->setPosition(1)
            ->setCreatedAt($now);

        $lesson = (new Lesson())
            ->setTitle('Lesson 1')
            ->setKind(LessonKind::VIDEO)
            ->setPosition(1)
            ->setDurationSeconds(300)
            ->setIsFreePreview(true)
            ->setCreatedAt($now);

        $section->addLesson($lesson);
        $course->addSection($section);
        $course->calculateDuration();

        $this->entityManager->persist($course);

        return $course;
    }

    private function createDummyProofFile(string $prefix): string
    {
        $dir = static::$kernel->getProjectDir().DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'teacher_verification';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $filename = $prefix.'_'.bin2hex(random_bytes(4)).'.pdf';
        $fullPath = $dir.DIRECTORY_SEPARATOR.$filename;
        file_put_contents($fullPath, "%PDF-1.4\n%MAAK test verification proof\n");
        $this->createdProofFiles[] = $fullPath;

        return $filename;
    }

    private function purgeDatabase(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            'TRUNCATE TABLE audit_log, course_moderation_event, lesson, course_section, course_school_level, course, subject, school_level, setting, admin_profile, teacher_profile, parent_profile, "user" RESTART IDENTITY CASCADE'
        );
        $this->entityManager->clear();
    }
}
