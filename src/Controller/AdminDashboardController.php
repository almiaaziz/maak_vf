<?php

namespace App\Controller;

use App\Entity\AdminProfile;
use App\Entity\Course;
use App\Entity\Order;
use App\Entity\Review;
use App\Entity\SchoolLevel;
use App\Entity\Subject;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\CourseStatus;
use App\Enum\SchoolCycle;
use App\Enum\UserRole;
use App\Enum\OrderStatus;
use App\Enum\ReviewStatus;
use App\Form\AdminUserType;
use App\Form\TeacherVerificationRejectionType;
use App\Repository\AdminProfileRepository;
use App\Repository\AuditLogRepository;
use App\Repository\CourseRepository;
use App\Repository\OrderRepository;
use App\Repository\ReviewRepository;
use App\Repository\TeacherProfileRepository;
use App\Repository\UserRepository;
use App\Service\AdminCourseModerationService;
use App\Service\CheckoutService;
use App\Service\AdminSettingsService;
use App\Service\AdminTaxonomyService;
use App\Service\AdminTeacherVerificationService;
use App\Service\AdminUserManagementService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(UserRole::ROLE_ADMIN->value)]
#[Route('/admin', name: 'app_admin_')]
final class AdminDashboardController extends AbstractController
{
    public function __construct(
        private readonly AdminProfileRepository $profiles,
        private readonly TeacherProfileRepository $teacherProfiles,
        private readonly CourseRepository $courses,
        private readonly UserRepository $userRepository,
        private readonly AuditLogRepository $auditLogs,
        private readonly AdminTeacherVerificationService $teacherVerificationService,
        private readonly AdminCourseModerationService $courseModerationService,
        private readonly AdminSettingsService $settingsService,
        private readonly AdminTaxonomyService $taxonomyService,
        private readonly AdminUserManagementService $userManagementService,
    ) {}

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        $totalUsers = $this->userRepository->countNonDeleted();
        $pendingTeachersList = $this->teacherVerificationService->listPending();
        $pendingCoursesList = $this->courseModerationService->listPendingQueue();
        $publishedCourses = $this->courses->countPublishedByVerifiedTeachers();

        $actionItems = [];
        foreach (array_slice($pendingTeachersList, 0, 4) as $teacher) {
            $actionItems[] = [
                'type' => 'TEACHER_VERIFICATION',
                'badgeStatus' => $teacher['verificationStatus'],
                'title' => $teacher['fullName'],
                'subtitle' => trim(($teacher['university'] ?: 'University') . ($teacher['fieldOfStudy'] ? ' · ' . $teacher['fieldOfStudy'] : '')),
                'date' => $teacher['submittedAt'],
                'route' => 'app_admin_teacher_verification_show',
                'routeParams' => ['id' => $teacher['id']],
                'actionLabel' => 'Review proof →',
            ];
        }

        foreach (array_slice($pendingCoursesList, 0, 4) as $course) {
            $actionItems[] = [
                'type' => 'COURSE_MODERATION',
                'badgeStatus' => $course['status'],
                'title' => $course['title'],
                'subtitle' => sprintf('By %s · %s', $course['teacherName'], $course['subject']),
                'date' => $course['submittedAt'],
                'route' => 'app_admin_pending_course',
                'routeParams' => ['id' => $course['id']],
                'actionLabel' => 'Review course →',
            ];
        }

        return $this->renderPage('dashboard', [
            'metrics' => [
                'totalUsers' => $totalUsers,
                'pendingTeachers' => count($pendingTeachersList),
                'pendingCourses' => count($pendingCoursesList),
                'publishedCourses' => $publishedCourses,
                // PLACEHOLDER (Phase 3): Replace with PurchaseRepository monthly sum once Purchase entity exists.
                'revenueThisMonth' => null,
            ],
            'actionItems' => $actionItems,
        ]);
    }

    #[Route('/users', name: 'users', methods: ['GET'])]
    public function users(Request $request): Response
    {
        $actingAdmin = $this->getUser();
        if (!$actingAdmin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $query = trim((string) $request->query->get('q', ''));
        $role = (string) $request->query->get('role', '');
        $status = strtoupper((string) $request->query->get('status', ''));
        $page = max(1, $request->query->getInt('page', 1));

        $pagination = $this->userManagementService->paginateUsers(
            query: $query !== '' ? $query : null,
            role: $role !== '' ? $role : null,
            status: $status !== '' ? $status : null,
            page: $page,
            actingAdmin: $actingAdmin,
        );

        return $this->render('dashboard/admin/users/index.html.twig', [
            ...$this->adminViewContext('users', 'Users'),
            'users' => $pagination['items'],
            'totalItems' => $pagination['totalItems'],
            'totalPages' => $pagination['totalPages'],
            'currentPage' => $pagination['currentPage'],
            'searchQuery' => $query,
            'selectedRole' => $role,
            'selectedStatus' => $status,
        ]);
    }

    #[Route('/users/new', name: 'users_new', methods: ['GET', 'POST'])]
    public function newUser(Request $request): Response
    {
        $form = $this->createForm(AdminUserType::class, [
            'firstName' => '',
            'lastName' => '',
            'email' => '',
            'role' => UserRole::ROLE_PARENT->value,
            'isSuperAdmin' => false,
            'temporaryPassword' => '',
        ], ['is_edit' => false]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array<string, mixed> $data */
            $data = $form->getData();

            try {
                $created = $this->userManagementService->createUser($data);
                $this->addFlash('success', sprintf('User "%s" created.', $created->getEmail()));

                return $this->redirectToRoute('app_admin_users');
            } catch (\InvalidArgumentException $exception) {
                $form->get('email')->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('dashboard/admin/users/form.html.twig', [
            ...$this->adminViewContext('users', 'Add user'),
            'isEdit' => false,
            'targetUser' => null,
            'userForm' => $form,
        ]);
    }

    #[Route('/users/{id}/edit', name: 'users_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function editUser(User $targetUser, Request $request): Response
    {
        $actingAdmin = $this->getUser();
        if (!$actingAdmin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(
            AdminUserType::class,
            $this->userManagementService->getFormData($targetUser),
            ['is_edit' => true],
        );

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array<string, mixed> $data */
            $data = $form->getData();

            try {
                $this->userManagementService->updateUser($targetUser, $data, $actingAdmin);
                $this->addFlash('success', sprintf('User "%s" updated.', $targetUser->getEmail()));

                return $this->redirectToRoute('app_admin_users');
            } catch (\InvalidArgumentException $exception) {
                $form->get('email')->addError(new FormError($exception->getMessage()));
            } catch (\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('dashboard/admin/users/form.html.twig', [
            ...$this->adminViewContext('users', 'Edit user'),
            'isEdit' => true,
            'targetUser' => $targetUser,
            'userForm' => $form,
        ]);
    }

    #[Route('/users/{id}/toggle-status', name: 'users_toggle_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleUserStatus(User $targetUser, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_user_status_'.$targetUser->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $actingAdmin = $this->getUser();
        if (!$actingAdmin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $newStatus = $this->userManagementService->toggleStatus($targetUser, $actingAdmin);
            $this->addFlash('success', sprintf(
                'User "%s" is now %s.',
                $targetUser->getEmail(),
                strtolower($newStatus),
            ));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_users');
    }

    #[Route('/users/{id}/delete', name: 'users_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteUser(User $targetUser, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_user_delete_'.$targetUser->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $actingAdmin = $this->getUser();
        if (!$actingAdmin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->userManagementService->softDelete($targetUser, $actingAdmin);
            $this->addFlash('success', sprintf('User "%s" has been soft deleted.', $targetUser->getEmail()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_users');
    }

    #[Route('/teacher-verification', name: 'teacher_verifications', methods: ['GET'])]
    public function teacherVerifications(): Response
    {
        return $this->render('dashboard/admin/teacher_verification/index.html.twig', [
            ...$this->adminViewContext('teacher-verification', 'Teacher verification'),
            'pendingTeachers' => $this->teacherVerificationService->listPending(),
        ]);
    }

    #[Route('/teacher-verification/{id}', name: 'teacher_verification_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function teacherVerificationShow(TeacherProfile $teacher): Response
    {
        $item = $this->teacherVerificationService->buildViewModel($teacher);

        return $this->render('dashboard/admin/teacher_verification/show.html.twig', [
            ...$this->adminViewContext('teacher-verification', 'Review — '.$item['fullName']),
            'item' => $item,
            'rejectionForm' => $this->createForm(TeacherVerificationRejectionType::class),
        ]);
    }

    #[Route('/teacher-verification/{id}/proof', name: 'teacher_verification_proof', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function teacherVerificationProof(TeacherProfile $teacher, Request $request): Response
    {
        $proof = $this->teacherVerificationService->getProofFileInfo($teacher);
        if ($proof === null) {
            throw $this->createNotFoundException('Verification proof file not found.');
        }

        $disposition = $request->query->getBoolean('download')
            ? ResponseHeaderBag::DISPOSITION_ATTACHMENT
            : ResponseHeaderBag::DISPOSITION_INLINE;

        $response = new BinaryFileResponse($proof['path']);
        $response->setContentDisposition($disposition, $proof['filename']);
        $response->headers->set('Content-Type', $proof['mimeType']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    #[Route('/teacher-verification/{id}/approve', name: 'teacher_verification_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approveTeacherVerification(TeacherProfile $teacher, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_verify_approve_'.$teacher->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->teacherVerificationService->approve($teacher, $admin);
            $teacherName = trim(($teacher->getFirstName() ?? '').' '.($teacher->getLastName() ?? ''))
                ?: ($teacher->getUser()?->getEmail() ?? 'Teacher');
            $this->addFlash('success', sprintf('Teacher "%s" has been approved and verified.', $teacherName));

            return $this->redirectToRoute('app_admin_teacher_verifications');
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_admin_teacher_verification_show', ['id' => $teacher->getId()]);
        }
    }

    #[Route('/teacher-verification/{id}/reject', name: 'teacher_verification_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rejectTeacherVerification(TeacherProfile $teacher, Request $request): Response
    {
        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $form = $this->createForm(TeacherVerificationRejectionType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $reason = (string) $form->get('rejectionReason')->getData();

            try {
                $this->teacherVerificationService->reject($teacher, $admin, $reason);
                $teacherName = trim(($teacher->getFirstName() ?? '').' '.($teacher->getLastName() ?? ''))
                    ?: ($teacher->getUser()?->getEmail() ?? 'Teacher');
                $this->addFlash('warning', sprintf('Verification for "%s" was rejected.', $teacherName));

                return $this->redirectToRoute('app_admin_teacher_verifications');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            } catch (\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());

                return $this->redirectToRoute('app_admin_teacher_verification_show', ['id' => $teacher->getId()]);
            }
        }

        $item = $this->teacherVerificationService->buildViewModel($teacher);

        return $this->render('dashboard/admin/teacher_verification/show.html.twig', [
            ...$this->adminViewContext('teacher-verification', 'Review — '.$item['fullName']),
            'item' => $item,
            'rejectionForm' => $form,
        ]);
    }

    #[Route('/courses', name: 'courses', methods: ['GET'])]
    public function courses(Request $request): Response
    {
        $selectedStatus = strtoupper(trim((string) $request->query->get('status', '')));
        if ($selectedStatus !== '' && CourseStatus::tryFrom($selectedStatus) === null) {
            $selectedStatus = '';
        }

        return $this->render('dashboard/admin/moderation/courses.html.twig', [
            ...$this->adminViewContext('courses', 'Courses'),
            'courses' => $this->courseModerationService->listAllCourses($selectedStatus !== '' ? $selectedStatus : null),
            'selectedStatus' => $selectedStatus,
            'statuses' => CourseStatus::cases(),
        ]);
    }

    #[Route('/courses/{id}', name: 'course_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function showCourse(Course $course): Response
    {
        $detail = $this->courseModerationService->buildCourseDetail($course);

        return $this->render('dashboard/admin/moderation/show.html.twig', [
            ...$this->adminViewContext('courses', 'Course — '.$detail['title']),
            'course' => $detail,
            'changesReason' => '',
            'changesError' => null,
            'rejectReason' => '',
            'rejectError' => null,
        ]);
    }

    #[Route('/courses/pending', name: 'pending_courses', methods: ['GET'])]
    public function pendingCourses(): Response
    {
        return $this->render('dashboard/admin/moderation/index.html.twig', [
            ...$this->adminViewContext('pending-courses', 'Course moderation'),
            'pendingCourses' => $this->courseModerationService->listPendingQueue(),
        ]);
    }

    #[Route('/courses/pending/{id}', name: 'pending_course', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function pendingCourse(Course $course): Response
    {
        $detail = $this->courseModerationService->buildCourseDetail($course);

        return $this->render('dashboard/admin/moderation/show.html.twig', [
            ...$this->adminViewContext('pending-courses', 'Review — '.$detail['title']),
            'course' => $detail,
            'changesReason' => '',
            'changesError' => null,
            'rejectReason' => '',
            'rejectError' => null,
        ]);
    }

    #[Route('/courses/pending/{id}/approve', name: 'pending_course_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approvePendingCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_approve_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->courseModerationService->approve($course, $admin);
            $this->addFlash('success', sprintf('Course "%s" has been approved. You can now publish it to the catalogue.', $course->getTitle()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_pending_course', ['id' => $course->getId()]);
    }

    #[Route('/courses/pending/{id}/publish', name: 'pending_course_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function publishModeratedCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_publish_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->courseModerationService->publish($course, $admin);
            $this->addFlash('success', sprintf('Course "%s" is now published on the marketplace.', $course->getTitle()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToModerationTarget($request, $course);
    }

    #[Route('/courses/pending/{id}/request-changes', name: 'pending_course_request_changes', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function requestChangesPendingCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_changes_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $reason = $request->request->getString('reason');

        try {
            $this->courseModerationService->requestChanges($course, $admin, $reason);
            $this->addFlash('warning', sprintf('Changes requested for "%s".', $course->getTitle()));

            return $this->redirectToRoute('app_admin_pending_courses');
        } catch (\InvalidArgumentException $exception) {
            $detail = $this->courseModerationService->buildCourseDetail($course);

            return $this->render('dashboard/admin/moderation/show.html.twig', [
                ...$this->adminViewContext('pending-courses', 'Review — '.$detail['title']),
                'course' => $detail,
                'changesReason' => trim($reason),
                'changesError' => $exception->getMessage(),
                'rejectReason' => '',
                'rejectError' => null,
            ]);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_admin_pending_course', ['id' => $course->getId()]);
        }
    }

    #[Route('/courses/pending/{id}/reject', name: 'pending_course_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rejectPendingCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_reject_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $reason = $request->request->getString('reason');

        try {
            $this->courseModerationService->reject($course, $admin, $reason);
            $this->addFlash('warning', sprintf('Course "%s" was rejected and archived.', $course->getTitle()));

            return $this->redirectToRoute('app_admin_pending_courses');
        } catch (\InvalidArgumentException $exception) {
            $detail = $this->courseModerationService->buildCourseDetail($course);

            return $this->render('dashboard/admin/moderation/show.html.twig', [
                ...$this->adminViewContext('pending-courses', 'Review — '.$detail['title']),
                'course' => $detail,
                'changesReason' => '',
                'changesError' => null,
                'rejectReason' => trim($reason),
                'rejectError' => $exception->getMessage(),
            ]);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_admin_pending_course', ['id' => $course->getId()]);
        }
    }

    #[Route('/courses/pending/{id}/unpublish', name: 'pending_course_unpublish', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function unpublishModeratedCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_unpublish_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->courseModerationService->unpublish($course, $admin, $request->request->getString('reason'));
            $this->addFlash('warning', sprintf('Course "%s" has been unpublished.', $course->getTitle()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToModerationTarget($request, $course);
    }

    #[Route('/courses/pending/{id}/suspend', name: 'pending_course_suspend', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function suspendModeratedCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_suspend_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->courseModerationService->suspend($course, $admin, $request->request->getString('reason'));
            $this->addFlash('warning', sprintf('Course "%s" has been suspended.', $course->getTitle()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToModerationTarget($request, $course);
    }

    #[Route('/courses/pending/{id}/restore', name: 'pending_course_restore', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function restoreModeratedCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_restore_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->courseModerationService->restore($course, $admin, $request->request->getString('reason'));
            $this->addFlash('success', sprintf('Course "%s" restored to unpublished status.', $course->getTitle()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToModerationTarget($request, $course);
    }

    private function redirectToModerationTarget(Request $request, Course $course): Response
    {
        if ($request->request->getString('_redirect') === 'courses') {
            return $this->redirectToRoute('app_admin_courses');
        }

        return $this->redirectToRoute('app_admin_pending_course', ['id' => $course->getId()]);
    }

    

        #[Route('/orders-payments', name: 'orders_payments', methods: ['GET'])]
    public function ordersPayments(Request $request, OrderRepository $orderRepository): Response
    {
        $statusFilter = strtoupper(trim((string) $request->query->get('status', '')));
        $statusEnum = $statusFilter !== '' ? OrderStatus::tryFrom($statusFilter) : null;

        $rows = [];
        // An unknown status in the URL shows an empty list instead of everything.
        if ($statusFilter === '' || $statusEnum !== null) {
            foreach ($orderRepository->findForAdmin($statusEnum) as $order) {
                $parent = $order->getParent();
                $item = $order->getItems()->first();
                $divisor = $order->getCurrency() === 'TND' ? 1000 : 100;

                $rows[] = [
                    'id' => $order->getId(),
                    'reference' => $order->getReference(),
                    'createdAt' => $order->getCreatedAt()->format('Y-m-d'),
                    'parentName' => trim(($parent?->getFirstName() ?? '').' '.($parent?->getLastName() ?? '')),
                    'parentEmail' => $parent?->getUser()?->getEmail() ?? '',
                    'courseTitle' => $item ? $item->getCourseTitle() : '',
                    'paymentMethod' => 'Simulated',
                    'amount' => $order->getTotalMinor() / $divisor,
                    'currency' => $order->getCurrency(),
                    'status' => $order->getStatus()->value,
                ];
            }
        }

        return $this->render('dashboard/admin/orders/index.html.twig', [
            ...$this->adminViewContext('orders-payments', 'Orders & payments'),
            'orders' => $rows,
            'selectedStatus' => $statusFilter,
        ]);
    }

    #[Route('/orders-payments/{id}/refund', name: 'orders_payments_refund', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function refundOrder(int $id, Request $request, OrderRepository $orderRepository, CheckoutService $checkoutService): Response
    {
        if (!$this->isCsrfTokenValid('admin_order_refund_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $order = $orderRepository->find($id);
        if (!$order instanceof Order) {
            throw $this->createNotFoundException('Order not found.');
        }

        try {
            $checkoutService->refund($order);
            $this->addFlash('success', sprintf('Order %s has been refunded.', $order->getReference()));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_orders_payments');
    }

    #[Route('/reviews', name: 'reviews', methods: ['GET'])]
    public function reviews(Request $request, ReviewRepository $reviewRepository): Response
    {
        $filter = strtoupper(trim((string) $request->query->get('status', 'PENDING')));
        $statusEnum = $filter !== '' && $filter !== 'ALL' ? ReviewStatus::tryFrom($filter) : null;

        $counts = ['ALL' => 0, 'PENDING' => 0, 'APPROVED' => 0, 'REJECTED' => 0];
        foreach ($reviewRepository->findForModeration() as $review) {
            ++$counts['ALL'];
            ++$counts[$review->getStatus()->value];
        }

        $rows = [];
        // An unknown status in the URL shows an empty list instead of everything.
        if ($filter === 'ALL' || $filter === '' || $statusEnum !== null) {
            foreach ($reviewRepository->findForModeration($statusEnum) as $review) {
                $parent = $review->getParent();
                $rows[] = [
                    'id' => $review->getId(),
                    'courseId' => $review->getCourse()?->getId(),
                    'courseTitle' => (string) $review->getCourse()?->getTitle(),
                    'parentName' => trim(($parent?->getFirstName() ?? '').' '.($parent?->getLastName() ?? '')),
                    'parentEmail' => $parent?->getUser()?->getEmail() ?? '',
                    'rating' => $review->getRating(),
                    'comment' => $review->getComment(),
                    'status' => $review->getStatus()->value,
                    'createdAt' => $review->getCreatedAt()->format('Y-m-d'),
                ];
            }
        }

        return $this->render('dashboard/admin/reviews/index.html.twig', [
            ...$this->adminViewContext('reviews', 'Reviews'),
            'reviews' => $rows,
            'selectedStatus' => $filter === '' ? 'PENDING' : $filter,
            'counts' => $counts,
        ]);
    }

    #[Route('/reviews/{id}/{decision}', name: 'reviews_moderate', requirements: ['id' => '\d+', 'decision' => 'approve|reject'], methods: ['POST'])]
    public function moderateReview(
        int $id,
        string $decision,
        Request $request,
        ReviewRepository $reviewRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('admin_review_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $review = $reviewRepository->find($id);
        if (!$review instanceof Review) {
            throw $this->createNotFoundException('Review not found.');
        }

        if ($decision === 'approve') {
            $review->approve();
            $this->addFlash('success', 'Review approved: it is now visible on the course page.');
        } else {
            $review->reject();
            $this->addFlash('success', 'Review rejected: it stays hidden.');
        }

        $entityManager->flush();

        return $this->redirectToRoute('app_admin_reviews', [
            'status' => $request->request->getString('_status', 'PENDING'),
        ]);
    }
    

    #[Route('/subjects', name: 'subjects', methods: ['GET'])]
    public function subjects(): Response
    {
        return $this->render('dashboard/admin/taxonomy/index.html.twig', [
            ...$this->adminViewContext('subjects', 'Subjects'),
            'isSchoolLevel' => false,
            'taxonomyTitle' => 'Subjects',
            'taxonomyEyebrow' => 'Catalogue taxonomy',
            'itemLabel' => 'Subject',
            'samplePlaceholder' => 'Geography',
            'csrfPrefix' => 'admin_subjects',
            'addRoute' => 'app_admin_subjects_add',
            'editRoute' => 'app_admin_subjects_edit',
            'toggleRoute' => 'app_admin_subjects_toggle',
            'moveRoute' => 'app_admin_subjects_move',
            'items' => $this->taxonomyService->listSubjects(),
            'cycles' => [],
        ]);
    }

    #[Route('/subjects/add', name: 'subjects_add', methods: ['POST'])]
    public function addSubject(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_subjects_add', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $subject = $this->taxonomyService->addSubject($request->request->getString('name'));
            $this->addFlash('success', sprintf('Subject "%s" added.', $subject->getName()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_subjects');
    }

    #[Route('/subjects/{id}/edit', name: 'subjects_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editSubject(Subject $subject, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_subjects_edit_'.$subject->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->taxonomyService->updateSubject($subject, $request->request->getString('name'));
            $this->addFlash('success', sprintf('Subject updated to "%s".', $subject->getName()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_subjects');
    }

    #[Route('/subjects/{id}/toggle', name: 'subjects_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleSubject(Subject $subject, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_subjects_toggle_'.$subject->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->taxonomyService->toggleSubject($subject);
        $this->addFlash('success', sprintf(
            'Subject "%s" is now %s.',
            $subject->getName(),
            $subject->isActive() ? 'active' : 'inactive',
        ));

        return $this->redirectToRoute('app_admin_subjects');
    }

    #[Route('/subjects/{id}/move', name: 'subjects_move', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function moveSubject(Subject $subject, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_subjects_move_'.$subject->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->taxonomyService->moveSubject($subject, $request->request->getString('direction', 'up'));
        $this->addFlash('success', 'Subject order updated.');

        return $this->redirectToRoute('app_admin_subjects');
    }

    #[Route('/school-levels', name: 'school_levels', methods: ['GET'])]
    public function schoolLevels(): Response
    {
        return $this->render('dashboard/admin/taxonomy/index.html.twig', [
            ...$this->adminViewContext('school-levels', 'School levels'),
            'isSchoolLevel' => true,
            'taxonomyTitle' => 'School levels',
            'taxonomyEyebrow' => 'Catalogue taxonomy',
            'itemLabel' => 'School level',
            'samplePlaceholder' => 'Primary (Grades 1-6)',
            'csrfPrefix' => 'admin_school_levels',
            'addRoute' => 'app_admin_school_levels_add',
            'editRoute' => 'app_admin_school_levels_edit',
            'toggleRoute' => 'app_admin_school_levels_toggle',
            'moveRoute' => 'app_admin_school_levels_move',
            'items' => $this->taxonomyService->listSchoolLevels(),
            'cycles' => SchoolCycle::activeCases(),
        ]);
    }

    #[Route('/school-levels/add', name: 'school_levels_add', methods: ['POST'])]
    public function addSchoolLevel(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_school_levels_add', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $level = $this->taxonomyService->addSchoolLevel(
                $request->request->getString('name'),
                $request->request->getString('code'),
                $request->request->getString('cycle', SchoolCycle::PRIMARY->value),
            );
            $this->addFlash('success', sprintf('School level "%s" added.', $level->getName()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_school_levels');
    }

    #[Route('/school-levels/{id}/edit', name: 'school_levels_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editSchoolLevel(SchoolLevel $level, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_school_levels_edit_'.$level->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->taxonomyService->updateSchoolLevel(
                $level,
                $request->request->getString('name'),
                $request->request->getString('code'),
                $request->request->getString('cycle', $level->getCycle()->value),
            );
            $this->addFlash('success', sprintf('School level updated to "%s".', $level->getName()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_school_levels');
    }

    #[Route('/school-levels/{id}/toggle', name: 'school_levels_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleSchoolLevel(SchoolLevel $level, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_school_levels_toggle_'.$level->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->taxonomyService->toggleSchoolLevel($level);
        $this->addFlash('success', sprintf(
            'School level "%s" is now %s.',
            $level->getName(),
            $level->isActive() ? 'active' : 'inactive',
        ));

        return $this->redirectToRoute('app_admin_school_levels');
    }

    #[Route('/school-levels/{id}/move', name: 'school_levels_move', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function moveSchoolLevel(SchoolLevel $level, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_school_levels_move_'.$level->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->taxonomyService->moveSchoolLevel($level, $request->request->getString('direction', 'up'));
        $this->addFlash('success', 'School level order updated.');

        return $this->redirectToRoute('app_admin_school_levels');
    }

    #[Route('/audit-logs', name: 'audit_logs', methods: ['GET'])]
    public function auditLogs(Request $request): Response
    {
        $selectedAction = strtoupper(trim((string) $request->query->get('action', '')));
        $selectedEntityType = trim((string) $request->query->get('entityType', ''));
        $query = trim((string) $request->query->get('q', ''));
        $page = max(1, $request->query->getInt('page', 1));

        $pagination = $this->auditLogs->paginateFiltered(
            action: $selectedAction !== '' ? $selectedAction : null,
            entityType: $selectedEntityType !== '' ? $selectedEntityType : null,
            query: $query !== '' ? $query : null,
            page: $page,
        );

        return $this->render('dashboard/admin/audit_logs/index.html.twig', [
            ...$this->adminViewContext('audit-logs', 'Audit logs'),
            'logs' => $pagination['items'],
            'totalItems' => $pagination['totalItems'],
            'totalPages' => $pagination['totalPages'],
            'currentPage' => $pagination['currentPage'],
            'availableActions' => $this->auditLogs->findDistinctActions(),
            'availableEntityTypes' => $this->auditLogs->findDistinctEntityTypes(),
            'selectedAction' => $selectedAction,
            'selectedEntityType' => $selectedEntityType,
            'searchQuery' => $query,
        ]);
    }

    #[Route('/settings', name: 'settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_settings', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $admin = $this->getUser();
            if (!$admin instanceof User) {
                throw $this->createAccessDeniedException();
            }

            try {
                $changesCount = $this->settingsService->saveSubmitted(
                    $request->request->all('settings'),
                    $request->request->getString('newKey'),
                    $request->request->getString('newValue'),
                    $admin,
                );

                if ($changesCount > 0) {
                    $this->addFlash('success', sprintf('%d platform %s saved.', $changesCount, $changesCount === 1 ? 'setting' : 'settings'));
                } else {
                    $this->addFlash('info', 'No setting changes detected.');
                }

                return $this->redirectToRoute('app_admin_settings');
            } catch (\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }
        }

        return $this->render('dashboard/admin/settings/index.html.twig', [
            ...$this->adminViewContext('settings', 'Settings'),
            'settings' => $this->settingsService->listAll(),
        ]);
    }

    #[Route('/{section}', name: 'section', requirements: ['section' => 'notifications'], methods: ['GET'])]
    public function section(string $section): Response
    {
        return $this->renderPage($section);
    }

    /** @param array<string, mixed> $extra */
    private function renderPage(string $section, array $extra = []): Response
    {
        return $this->render('dashboard/admin/index.html.twig', [
            ...$this->adminViewContext($section, ucfirst(str_replace('-', ' ', $section))),
            ...$extra,
        ]);
    }

    /** @return array<string, mixed> */
    private function adminViewContext(string $section, string $sectionTitle): array
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findOneBy(['user' => $user]);
        $name = $profile instanceof AdminProfile ? trim((string) $profile->getDisplayName()) : '';
        $displayName = $name !== '' ? $name : $user->getUserIdentifier();

        return [
            'section' => $section,
            'sectionTitle' => $sectionTitle,
            'profile' => $profile,
            'displayName' => $displayName,
            'initial' => strtoupper(substr($displayName, 0, 1)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function loadSampleAdminOrders(Request $request): array
    {
        $default = $this->sampleAdminOrders();
        if (!$request->hasSession()) {
            return $default;
        }

        /** @var list<array<string, mixed>> $stored */
        $stored = $request->getSession()->get('admin_orders_payments', $default);

        return $stored;
    }

    /** @param list<array<string, mixed>> $orders */
    private function saveSampleAdminOrders(Request $request, array $orders): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set('admin_orders_payments', $orders);
        }
    }

    /** @return list<array<string, mixed>> */
    private function sampleAdminOrders(): array
    {
        return [
            [
                'id' => 'ord-105',
                'reference' => 'ORD-2026-105',
                'createdAt' => '2026-12-15',
                'parentName' => 'Amel Ben Youssef',
                'parentEmail' => 'amel.benyoussef@example.com',
                'courseTitle' => 'Algebra Essentials: From Basics to Confidence',
                'paymentMethod' => 'Bank card',
                'amount' => 25,
                'currency' => 'TND',
                'status' => 'PAID',
            ],
            [
                'id' => 'ord-104',
                'reference' => 'ORD-2026-104',
                'createdAt' => '2026-12-14',
                'parentName' => 'Sonia Ben Ali',
                'parentEmail' => 'sonia.benali@example.com',
                'courseTitle' => 'Physics Made Simple: Motion & Energy',
                'paymentMethod' => 'D17',
                'amount' => 35,
                'currency' => 'TND',
                'status' => 'PAID',
            ],
            [
                'id' => 'ord-103',
                'reference' => 'ORD-2026-103',
                'createdAt' => '2026-12-12',
                'parentName' => 'Karim Gharbi',
                'parentEmail' => 'karim.gharbi@example.com',
                'courseTitle' => 'Everyday English for Young Learners',
                'paymentMethod' => 'Bank card',
                'amount' => 20,
                'currency' => 'TND',
                'status' => 'PAID',
            ],
            [
                'id' => 'ord-102',
                'reference' => 'ORD-2026-102',
                'createdAt' => '2026-12-10',
                'parentName' => 'Meriem Jaziri',
                'parentEmail' => 'meriem.jaziri@example.com',
                'courseTitle' => 'Chemistry Foundations: Matter & Reactions',
                'paymentMethod' => 'Sobflous',
                'amount' => 30,
                'currency' => 'TND',
                'status' => 'PENDING',
            ],
            [
                'id' => 'ord-101',
                'reference' => 'ORD-2026-101',
                'createdAt' => '2026-12-06',
                'parentName' => 'Hichem Mansouri',
                'parentEmail' => 'hichem.mansouri@example.com',
                'courseTitle' => 'French Grammar with Confidence',
                'paymentMethod' => 'Bank card',
                'amount' => 22,
                'currency' => 'TND',
                'status' => 'FAILED',
            ],
            [
                'id' => 'ord-100',
                'reference' => 'ORD-2026-100',
                'createdAt' => '2026-11-28',
                'parentName' => 'Salma Ayari',
                'parentEmail' => 'salma.ayari@example.com',
                'courseTitle' => 'Geometry Workshop: Shapes & Proofs',
                'paymentMethod' => 'D17',
                'amount' => 15,
                'currency' => 'TND',
                'status' => 'REFUNDED',
            ],
        ];
    }
}
