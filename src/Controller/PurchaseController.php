<?php

namespace App\Controller;

use App\Entity\Course;
use App\Entity\Order;
use App\Entity\ParentProfile;
use App\Entity\Review;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Enum\UserRole;
use App\Repository\CourseRepository;
use App\Repository\EnrollmentRepository;
use App\Repository\OrderRepository;
use App\Repository\ParentProfileRepository;
use App\Repository\ReviewRepository;
use App\Service\CatalogueProvider;
use App\Service\CheckoutService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Phase 3: checkout, simulated payment and reviews (parents only).
 */
#[IsGranted(UserRole::ROLE_PARENT->value)]
final class PurchaseController extends AbstractController
{
    public function __construct(
        private readonly CourseRepository $courses,
        private readonly CatalogueProvider $catalogue,
        private readonly ParentProfileRepository $parents,
        private readonly OrderRepository $orders,
        private readonly EnrollmentRepository $enrollments,
        private readonly ReviewRepository $reviews,
        private readonly CheckoutService $checkoutService,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    #[Route('/checkout/{courseId}', name: 'app_checkout', requirements: ['courseId' => '\d+'], methods: ['GET', 'POST'])]
    public function checkout(int $courseId): Response
    {
        [$course, $courseView] = $this->loadCourse($courseId);

        try {
            $order = $this->checkoutService->startOrder($this->currentParent(), $course);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_course_show', ['id' => $courseId]);
        }

        return $this->render('pages/checkout.html.twig', [
            'course' => $courseView,
            'purchase' => $this->purchaseView($order),
        ]);
    }

    #[Route('/payment/{courseId}', name: 'app_payment_status', requirements: ['courseId' => '\d+'], methods: ['GET', 'POST'])]
    public function payment(int $courseId, Request $request): Response
    {
        if ($request->isMethod('POST') && !$this->isCsrfTokenValid('checkout', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid checkout token.');
        }
        
        if ($request->isMethod('POST')) {
            // Turbo only displays a form POST if the server answers with a redirect.
            return $this->redirectToRoute('app_payment_status', ['courseId' => $courseId], Response::HTTP_SEE_OTHER);
        }

        [$course, $courseView] = $this->loadCourse($courseId);

        try {
            $order = $this->checkoutService->startOrder($this->currentParent(), $course);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_course_show', ['id' => $courseId]);
        }

        return $this->render('pages/payment.html.twig', [
            'course' => $courseView,
            'courseId' => $courseId,
            'purchase' => $this->purchaseView($order),
        ]);
    }

    #[Route('/payment/{courseId}/process', name: 'app_payment_process', requirements: ['courseId' => '\d+'], methods: ['POST'])]
    public function process(int $courseId, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('payment_'.$courseId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid payment token.');
        }

        $course = $this->courses->find($courseId);
        if (!$course instanceof Course) {
            throw $this->createNotFoundException('Course not found.');
        }

        $order = $this->orders->findPendingForCourse($this->currentParent(), $course);
        if (!$order instanceof Order) {
            $this->addFlash('error', 'No pending order found for this course.');

            return $this->redirectToRoute('app_checkout', ['courseId' => $courseId]);
        }

        $simulateSuccess = $request->request->getString('outcome') === 'success';

        try {
            $this->checkoutService->pay($order, $simulateSuccess);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_course_show', ['id' => $courseId]);
        }

        return $this->redirectToRoute($simulateSuccess ? 'app_payment_success' : 'app_payment_failed', [
            'courseId' => $courseId,
        ]);
    }

    #[Route('/payment/{courseId}/success', name: 'app_payment_success', requirements: ['courseId' => '\d+'], methods: ['GET'])]
    public function paymentSuccess(int $courseId): Response
    {
        [$course, $courseView] = $this->loadCourse($courseId);
        $order = $this->orders->findLatestForCourseWithStatus($this->currentParent(), $course, OrderStatus::PAID);
        if (!$order instanceof Order) {
            return $this->redirectToRoute('app_checkout', ['courseId' => $courseId]);
        }

        return $this->render('pages/payment_success.html.twig', [
            'course' => $courseView,
            'purchase' => $this->purchaseView($order),
        ]);
    }

    #[Route('/payment/{courseId}/failed', name: 'app_payment_failed', requirements: ['courseId' => '\d+'], methods: ['GET'])]
    public function paymentFailed(int $courseId): Response
    {
        [$course, $courseView] = $this->loadCourse($courseId);
        $order = $this->orders->findLatestForCourseWithStatus($this->currentParent(), $course, OrderStatus::FAILED);
        if (!$order instanceof Order) {
            return $this->redirectToRoute('app_checkout', ['courseId' => $courseId]);
        }

        return $this->render('pages/payment_failed.html.twig', [
            'course' => $courseView,
            'purchase' => $this->purchaseView($order),
        ]);
    }

    #[Route('/courses/{id}/review', name: 'app_course_review', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function review(int $id, Request $request): Response
    {
        [$course, $courseView] = $this->loadCourse($id);
        $parent = $this->currentParent();

        if (!$this->enrollments->isEnrolled($parent, $course)) {
            $this->addFlash('error', 'Only families who bought this course can review it.');

            return $this->redirectToRoute('app_course_show', ['id' => $id]);
        }

        if ($this->reviews->findOneByParentAndCourse($parent, $course) instanceof Review) {
            $this->addFlash('error', 'You have already reviewed this course.');

            return $this->redirectToRoute('app_course_show', ['id' => $id]);
        }

        $errors = [];
        $formData = ['rating' => 0, 'comment' => ''];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('course_review_'.$id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $rating = $request->request->getInt('rating', 0);
            $comment = trim($request->request->getString('comment'));
            $formData = ['rating' => $rating, 'comment' => $comment];

            if ($rating < 1 || $rating > 5) {
                $errors['rating'] = 'Please select a rating between 1 and 5 stars.';
            }

            if (mb_strlen($comment) > 1000) {
                $errors['comment'] = 'Your review comment must be 1000 characters or fewer.';
            }

            if ($errors === []) {
                $this->entityManager->persist(new Review($course, $parent, $rating, $comment));
                $this->entityManager->flush();

                $this->addFlash('success', 'Thank you! Your review has been submitted and will appear after moderation.');

                return $this->redirectToRoute('app_course_show', ['id' => $id]);
            }
        }

        return $this->render('catalogue/review.html.twig', [
            'course' => $courseView,
            'formData' => $formData,
            'errors' => $errors,
        ], new Response(status: $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * @return array{0: Course, 1: array<string, mixed>} the entity and its public view data
     */
    private function loadCourse(int $courseId): array
    {
        $course = $this->courses->findOnePublished($courseId);
        $detail = $this->catalogue->getCourseDetail($courseId);
        if (!$course instanceof Course || $detail === null) {
            throw $this->createNotFoundException('Course not found.');
        }

        return [$course, $detail['course']];
    }

    private function currentParent(): ParentProfile
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $parent = $this->parents->findOneBy(['user' => $user]);
        if (!$parent instanceof ParentProfile) {
            throw $this->createAccessDeniedException('A parent profile is required.');
        }

        return $parent;
    }

    /**
     * Same keys as the old sample purchase, so the existing templates keep working.
     *
     * @return array<string, mixed>
     */
    private function purchaseView(Order $order): array
    {
        $divisor = $order->getCurrency() === 'TND' ? 1000 : 100;
        $amount = rtrim(rtrim(number_format($order->getTotalMinor() / $divisor, 3, '.', ''), '0'), '.');
        $item = $order->getItems()->first();

        return [
            'reference' => $order->getReference(),
            'courseId' => $item ? $item->getCourse()?->getId() : null,
            'courseTitle' => $item ? $item->getCourseTitle() : '',
            'amount' => $amount,
            'currency' => $order->getCurrency(),
            'status' => $order->getStatus()->value,
            'createdAt' => $order->getCreatedAt()->format('Y-m-d'),
        ];
    }
}