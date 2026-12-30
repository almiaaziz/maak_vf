<?php

namespace App\Tests\Service;

use App\Entity\Course;
use App\Entity\Order;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\OrderStatus;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Repository\EnrollmentRepository;
use App\Repository\OrderRepository;
use App\Service\CheckoutService;
use App\Service\Payment\FakePaymentGateway;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CheckoutServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CheckoutService $checkout;
    private EnrollmentRepository $enrollments;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = static::getContainer()->get('doctrine')->getManager();
        /** @var OrderRepository $orders */
        $orders = $this->em->getRepository(Order::class);
        /** @var EnrollmentRepository $enrollments */
        $enrollments = $this->em->getRepository(\App\Entity\Enrollment::class);
        $this->enrollments = $enrollments;
        $this->checkout = new CheckoutService($this->em, $orders, $enrollments, new FakePaymentGateway());

        // Everything the test writes is rolled back in tearDown().
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    #[Test]
    public function successful_payment_marks_the_order_paid_and_enrolls_the_parent(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 35000);

        $order = $this->checkout->startOrder($parent, $course);
        self::assertSame(OrderStatus::PENDING, $order->getStatus());
        self::assertSame(35000, $order->getTotalMinor());

        $this->checkout->pay($order, true);

        self::assertSame(OrderStatus::PAID, $order->getStatus());
        self::assertNotNull($order->getPaidAt());
        self::assertTrue($this->enrollments->isEnrolled($parent, $course));
    }

    #[Test]
    public function failed_payment_marks_the_order_failed_and_gives_no_access(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 20000);

        $order = $this->checkout->startOrder($parent, $course);
        $this->checkout->pay($order, false);

        self::assertSame(OrderStatus::FAILED, $order->getStatus());
        self::assertFalse($this->enrollments->isEnrolled($parent, $course));
    }

    #[Test]
    public function a_pending_order_is_reused_instead_of_creating_a_duplicate(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 20000);

        $first = $this->checkout->startOrder($parent, $course);
        $second = $this->checkout->startOrder($parent, $course);

        self::assertSame($first->getId(), $second->getId());
    }

    #[Test]
    public function a_course_already_owned_cannot_be_bought_again(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 20000);
        $this->checkout->pay($this->checkout->startOrder($parent, $course), true);

        $this->expectException(\DomainException::class);
        $this->checkout->startOrder($parent, $course);
    }

    #[Test]
    public function a_paid_order_cannot_be_paid_twice(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 20000);
        $order = $this->checkout->startOrder($parent, $course);
        $this->checkout->pay($order, true);

        $this->expectException(\DomainException::class);
        $this->checkout->pay($order, true);
    }

    #[Test]
    public function an_unpublished_course_cannot_be_bought(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::DRAFT, 20000);

        $this->expectException(\DomainException::class);
        $this->checkout->startOrder($parent, $course);
    }

    #[Test]
    public function refunding_a_paid_order_removes_the_course_access(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 20000);
        $order = $this->checkout->startOrder($parent, $course);
        $this->checkout->pay($order, true);

        $this->checkout->refund($order);

        self::assertSame(OrderStatus::REFUNDED, $order->getStatus());
        self::assertFalse($this->enrollments->isEnrolled($parent, $course));
    }

    #[Test]
    public function only_paid_orders_can_be_refunded(): void
    {
        $parent = $this->createParent();
        $course = $this->createCourse(CourseStatus::PUBLISHED, 20000);
        $order = $this->checkout->startOrder($parent, $course);

        $this->expectException(\DomainException::class);
        $this->checkout->refund($order);
    }

    private function createParent(): ParentProfile
    {
        $user = (new User())
            ->setEmail('parent-'.uniqid('', true).'@test.local')
            ->setRoles([UserRole::ROLE_PARENT->value])
            ->setPassword('hash-'.uniqid('', true))
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setTermsAcceptedAt(new \DateTimeImmutable())
            ->setCreatedAt(new \DateTimeImmutable());

        $parent = (new ParentProfile())
            ->setUser($user)
            ->setFirstName('Test')
            ->setLastName('Parent')
            ->setPhone('+21620000000');

        $this->em->persist($user);
        $this->em->persist($parent);
        $this->em->flush();

        return $parent;
    }

    private function createCourse(CourseStatus $status, int $priceMinor): Course
    {
        $user = (new User())
            ->setEmail('teacher-'.uniqid('', true).'@test.local')
            ->setRoles([UserRole::ROLE_TEACHER->value])
            ->setPassword('hash-'.uniqid('', true))
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setTermsAcceptedAt(new \DateTimeImmutable())
            ->setCreatedAt(new \DateTimeImmutable());

        $teacher = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Test')
            ->setLastName('Teacher')
            ->setUniversity('Test University')
            ->setFieldOfStudy('Physics')
            ->setPhone('+21621000000')
            ->setAcademicDegree('Master')
            ->setVerificationStatus(VerificationStatus::VERIFIED->value);

        $course = (new Course())
            ->setTeacher($teacher)
            ->setTitle('Test course')
            ->setShortDescription('A course used by the automated tests')
            ->setLanguage('English')
            ->setPriceMinor($priceMinor)
            ->setCurrency('TND')
            ->setStatus($status);

        $this->em->persist($user);
        $this->em->persist($teacher);
        $this->em->persist($course);
        $this->em->flush();

        return $course;
    }
}