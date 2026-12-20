<?php

namespace App\Tests\Teacher;

use App\Entity\Course;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class TeacherAccessControlTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    /** @var list<User> */
    private array $createdUsers = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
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

    public function testAnonymousUserIsRedirectedToLoginFromTeacherRoutes(): void
    {
        foreach (['/teacher/dashboard', '/teacher/courses/new', '/teacher/profile', '/teacher/verification'] as $path) {
            $this->client->request('GET', $path);

            self::assertResponseRedirects('/login', Response::HTTP_FOUND, sprintf('Expected %s to redirect to /login.', $path));
        }
    }

    public function testParentIsBlockedFromTeacherArea(): void
    {
        $parent = $this->createParentUser();
        $this->client->loginUser($parent);

        foreach (['/teacher/dashboard', '/teacher/courses/new', '/teacher/profile', '/teacher/verification'] as $path) {
            $this->client->request('GET', $path);

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, sprintf('Parent should receive 403 on %s.', $path));
        }
    }

    public function testUnverifiedTeacherCannotCreateCourseByDirectUrl(): void
    {
        foreach ([VerificationStatus::NOT_SUBMITTED, VerificationStatus::PENDING, VerificationStatus::REJECTED] as $status) {
            [$user] = $this->createTeacherUser($status);
            $this->client->loginUser($user);

            $this->client->request('GET', '/teacher/dashboard');
            self::assertResponseIsSuccessful();

            $this->client->request('GET', '/teacher/courses/new');
            self::assertResponseStatusCodeSame(
                Response::HTTP_FORBIDDEN,
                sprintf('Teacher with %s status must be refused on GET /teacher/courses/new.', $status->value),
            );

            $this->client->request('POST', '/teacher/courses/new');
            self::assertResponseStatusCodeSame(
                Response::HTTP_FORBIDDEN,
                sprintf('Teacher with %s status must be refused on POST /teacher/courses/new.', $status->value),
            );
        }
    }

    public function testVerifiedTeacherCanOpenCreateCourseAndCannotEditAnotherTeachersCourse(): void
    {
        [$ownerUser, $ownerProfile] = $this->createTeacherUser(VerificationStatus::VERIFIED);
        [$otherUser] = $this->createTeacherUser(VerificationStatus::VERIFIED);

        $course = (new Course())
            ->setTeacher($ownerProfile)
            ->setTitle('Owner Course '.bin2hex(random_bytes(3)))
            ->setShortDescription('Short overview')
            ->setDescription('Detailed course content')
            ->setLanguage('French')
            ->setPriceMinor(20000)
            ->setCurrency('TND')
            ->setStatus(CourseStatus::DRAFT)
            ->setCreatedAt(new \DateTimeImmutable());

        $this->entityManager->persist($course);
        $this->entityManager->flush();

        $this->client->loginUser($ownerUser);
        $this->client->request('GET', '/teacher/courses/new');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/teacher/courses/%d/edit', $course->getId()));
        self::assertResponseIsSuccessful();

        $this->client->loginUser($otherUser);
        $this->client->request('GET', sprintf('/teacher/courses/%d/edit', $course->getId()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/teacher/courses/%d/curriculum', $course->getId()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function createParentUser(): User
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail('parent_test_'.bin2hex(random_bytes(5)).'@maak.test')
            ->setPassword('hashed_test_'.bin2hex(random_bytes(8)))
            ->setRoles([UserRole::ROLE_PARENT->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $profile = (new ParentProfile())
            ->setUser($user)
            ->setFirstName('Test')
            ->setLastName('Parent')
            ->setPhone('+216 20 000 000');

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->createdUsers[] = $user;

        return $user;
    }

    /**
     * @return array{0: User, 1: TeacherProfile}
     */
    private function createTeacherUser(VerificationStatus $status): array
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail('teacher_test_'.bin2hex(random_bytes(5)).'@maak.test')
            ->setPassword('hashed_test_'.bin2hex(random_bytes(8)))
            ->setRoles([UserRole::ROLE_TEACHER->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Demo')
            ->setLastName('Teacher')
            ->setUniversity('University of Tunis')
            ->setFieldOfStudy('Mathematics')
            ->setAcademicDegree('Master')
            ->setPhone('+216 20 123 456')
            ->setVerificationStatus($status->value);

        if ($status === VerificationStatus::VERIFIED) {
            $profile->setVerifiedAt($now);
        }

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->createdUsers[] = $user;

        return [$user, $profile];
    }
}
