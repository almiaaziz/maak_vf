<?php

namespace App\Service;

use App\Entity\Course;
use App\Entity\Enrollment;
use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\ParentProfile;
use App\Enum\CourseStatus;
use App\Enum\OrderStatus;
use App\Repository\EnrollmentRepository;
use App\Repository\OrderRepository;
use App\Service\Payment\PaymentGatewayInterface;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CheckoutService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OrderRepository $orders,
        private EnrollmentRepository $enrollments,
        private PaymentGatewayInterface $gateway,
    ) {}

    /**
     * Creates a PENDING order, or reuses the parent's pending one for the same course.
     *
     * @throws \DomainException when the course cannot be bought
     */
    public function startOrder(ParentProfile $parent, Course $course): Order
    {
        if ($course->isDeleted() || $course->getStatus() !== CourseStatus::PUBLISHED) {
            throw new \DomainException('This course is not available for purchase.');
        }

        if ($this->enrollments->isEnrolled($parent, $course)) {
            throw new \DomainException('You already own this course.');
        }

        $existing = $this->orders->findPendingForCourse($parent, $course);
        if ($existing instanceof Order) {
            return $existing;
        }

        $order = (new Order())->setParent($parent);
        $order->addItem(OrderItem::forCourse($course));

        $this->entityManager->persist($order);
        $this->entityManager->flush();

        return $order;
    }

    /**
     * Runs the simulated payment. PAID creates one Enrollment per course; FAILED only changes the status.
     *
     * @throws \DomainException when the order was already processed
     */
    public function pay(Order $order, bool $simulateSuccess): void
    {
        if ($order->getStatus() !== OrderStatus::PENDING) {
            throw new \DomainException('This order has already been processed.');
        }

        $this->entityManager->wrapInTransaction(function () use ($order, $simulateSuccess): void {
            if (!$this->gateway->charge($order, $simulateSuccess)) {
                $order->markFailed();

                return;
            }

            $order->markPaid();

            $parent = $order->getParent();
            foreach ($order->getItems() as $item) {
                $course = $item->getCourse();
                if ($parent === null || $course === null || $this->enrollments->isEnrolled($parent, $course)) {
                    continue;
                }

                $this->entityManager->persist(new Enrollment($parent, $course, $order));
            }
        });
    }

    
    /**
     * Refunds a PAID order and removes the course access it granted.
     *
     * @throws \DomainException when the order is not PAID
     */
    public function refund(Order $order): void
    {
        if ($order->getStatus() !== OrderStatus::PAID) {
            throw new \DomainException('Only paid orders can be refunded.');
        }

        $this->entityManager->wrapInTransaction(function () use ($order): void {
            $order->markRefunded();

            foreach ($this->enrollments->findBy(['sourceOrder' => $order]) as $enrollment) {
                $this->entityManager->remove($enrollment);
            }
        });
    }
}