<?php

namespace App\Tests\Teacher;

use App\Entity\Course;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Repository\TeacherProfileRepository;
use App\Security\Voter\CourseVoter;
use App\Service\TeacherStatsProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class CourseVoterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private CourseVoter $voter;

    /** @var list<User> */
    private array $createdUsers = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->voter = new CourseVoter(
            $container->get(TeacherProfileRepository::class),
            $container->get(TeacherStatsProvider::class),
        );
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

    public function testCreateAllowedOnlyForVerifiedTeachersWithProfile(): void
    {
        $parent = $this->persistUser(UserRole::ROLE_PARENT);
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->voter->vote($this->tokenFor($parent), null, [CourseVoter::CREATE]),
        );

        $teacherWithoutProfile = $this->persistUser(UserRole::ROLE_TEACHER);
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->voter->vote($this->tokenFor($teacherWithoutProfile), null, [CourseVoter::CREATE]),
        );

        foreach ([VerificationStatus::NOT_SUBMITTED, VerificationStatus::PENDING, VerificationStatus::REJECTED] as $status) {
            [$unverifiedUser] = $this->persistTeacherWithProfile($status);
            self::assertSame(
                VoterInterface::ACCESS_DENIED,
                $this->voter->vote($this->tokenFor($unverifiedUser), null, [CourseVoter::CREATE]),
                sprintf('Expected COURSE_CREATE to be denied for status %s.', $status->value),
            );
        }

        [$verifiedUser] = $this->persistTeacherWithProfile(VerificationStatus::VERIFIED);
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->voter->vote($this->tokenFor($verifiedUser), null, [CourseVoter::CREATE]),
        );
    }

    public function testEditAndDeleteAllowedOnlyForCourseOwner(): void
    {
        [$ownerUser, $ownerProfile] = $this->persistTeacherWithProfile(VerificationStatus::VERIFIED);
        [$otherUser] = $this->persistTeacherWithProfile(VerificationStatus::VERIFIED);

        $course = (new Course())
            ->setTeacher($ownerProfile)
            ->setTitle('Voter Ownership Course')
            ->setShortDescription('Short overview')
            ->setLanguage('French')
            ->setPriceMinor(15000)
            ->setCurrency('TND')
            ->setStatus(CourseStatus::DRAFT)
            ->setCreatedAt(new \DateTimeImmutable());

        $this->entityManager->persist($course);
        $this->entityManager->flush();

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->voter->vote($this->tokenFor($ownerUser), $course, [CourseVoter::EDIT]),
        );
        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            $this->voter->vote($this->tokenFor($ownerUser), $course, [CourseVoter::DELETE]),
        );

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->voter->vote($this->tokenFor($otherUser), $course, [CourseVoter::EDIT]),
        );
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $this->voter->vote($this->tokenFor($otherUser), $course, [CourseVoter::DELETE]),
        );
    }

    public function testAbstainsOnUnsupportedAttributes(): void
    {
        [$verifiedUser] = $this->persistTeacherWithProfile(VerificationStatus::VERIFIED);

        self::assertSame(
            VoterInterface::ACCESS_ABSTAIN,
            $this->voter->vote($this->tokenFor($verifiedUser), null, ['UNSUPPORTED_ATTR']),
        );
    }

    private function tokenFor(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    private function persistUser(UserRole $role): User
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail('voter_test_'.bin2hex(random_bytes(5)).'@maak.test')
            ->setPassword('hashed_test_'.bin2hex(random_bytes(8)))
            ->setRoles([$role->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->createdUsers[] = $user;

        return $user;
    }

    /**
     * @return array{0: User, 1: TeacherProfile}
     */
    private function persistTeacherWithProfile(VerificationStatus $status): array
    {
        $user = $this->persistUser(UserRole::ROLE_TEACHER);
        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Voter')
            ->setLastName('Teacher')
            ->setUniversity('University of Carthage')
            ->setFieldOfStudy('Physics')
            ->setAcademicDegree('Master')
            ->setPhone('+216 20 777 888')
            ->setVerificationStatus($status->value);

        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        return [$user, $profile];
    }
}
