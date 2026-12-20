<?php

namespace App\Controller;

use App\Entity\AdminProfile;
use App\Entity\User;
use App\Enum\UserRole;
use App\Repository\AdminProfileRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(UserRole::ROLE_ADMIN->value)]
#[Route('/admin', name: 'app_admin_')]
final class AdminDashboardController extends AbstractController
{
    public function __construct(private readonly AdminProfileRepository $profiles) {}

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $totalUsers = count($this->loadSampleUsers($request));
        $pendingTeachers = count(array_filter(
            $this->loadSampleTeacherVerifications($request),
            static fn (array $item): bool => ($item['verificationStatus'] ?? '') === 'PENDING',
        ));
        $pendingCourses = count(array_filter(
            $this->loadSampleModerationCourses($request),
            static fn (array $course): bool => ($course['status'] ?? '') === 'PENDING_REVIEW',
        ));
        $revenueThisMonth = array_sum(array_map(
            static fn (array $order): int => ($order['status'] ?? '') === 'PAID' && str_starts_with((string) ($order['createdAt'] ?? ''), '2026-12')
                ? (int) $order['amount']
                : 0,
            $this->loadSampleAdminOrders($request),
        ));

        return $this->renderPage('dashboard', [
            'metrics' => [
                'totalUsers' => $totalUsers,
                'pendingTeachers' => $pendingTeachers,
                'pendingCourses' => $pendingCourses,
                'revenueThisMonth' => $revenueThisMonth,
            ],
        ]);
    }

    #[Route('/users', name: 'users', methods: ['GET'])]
    public function users(Request $request): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $role = (string) $request->query->get('role', '');
        $status = strtoupper((string) $request->query->get('status', ''));

        $users = array_values(array_filter(
            $this->loadSampleUsers($request),
            static function (array $user) use ($query, $role, $status): bool {
                if ($role !== '' && $user['role'] !== $role) {
                    return false;
                }
                if ($status !== '' && $user['status'] !== $status) {
                    return false;
                }
                if ($query !== '') {
                    $haystack = $user['firstName'].' '.$user['lastName'].' '.$user['email'];
                    if (stripos($haystack, $query) === false) {
                        return false;
                    }
                }

                return true;
            },
        ));

        return $this->render('dashboard/admin/users/index.html.twig', [
            ...$this->adminViewContext('users', 'Users'),
            'users' => $users,
            'searchQuery' => $query,
            'selectedRole' => $role,
            'selectedStatus' => $status,
        ]);
    }

    #[Route('/users/new', name: 'users_new', methods: ['GET', 'POST'])]
    public function newUser(Request $request): Response
    {
        $formData = [
            'firstName' => '',
            'lastName' => '',
            'email' => '',
            'role' => 'ROLE_PARENT',
        ];
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_user_new', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            [$formData, $errors] = $this->validateUserForm($request, false);

            if ($errors === []) {
                $users = $this->loadSampleUsers($request);
                array_unshift($users, [
                    'id' => 'usr-'.bin2hex(random_bytes(3)),
                    'firstName' => $formData['firstName'],
                    'lastName' => $formData['lastName'],
                    'email' => $formData['email'],
                    'role' => $formData['role'],
                    'roleLabel' => $this->roleLabel($formData['role']),
                    'status' => 'PENDING_VERIFICATION',
                    'createdAt' => '2026-12-15',
                ]);
                $this->saveSampleUsers($request, $users);

                $this->addFlash('success', sprintf('User "%s" created (preview only).', $formData['email']));

                return $this->redirectToRoute('app_admin_users');
            }
        }

        return $this->render('dashboard/admin/users/form.html.twig', [
            ...$this->adminViewContext('users', 'Add user'),
            'isEdit' => false,
            'userId' => null,
            'formData' => $formData,
            'errors' => $errors,
        ]);
    }

    #[Route('/users/{id}/edit', name: 'users_edit', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET', 'POST'])]
    public function editUser(string $id, Request $request): Response
    {
        $userItem = $this->findSampleUser($id, $request);
        $formData = [
            'firstName' => $userItem['firstName'],
            'lastName' => $userItem['lastName'],
            'email' => $userItem['email'],
            'role' => $userItem['role'],
        ];
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_user_edit_'.$id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            [$formData, $errors] = $this->validateUserForm($request, true);

            if ($errors === []) {
                $users = $this->loadSampleUsers($request);
                foreach ($users as &$item) {
                    if ($item['id'] === $id) {
                        $item['firstName'] = $formData['firstName'];
                        $item['lastName'] = $formData['lastName'];
                        $item['email'] = $formData['email'];
                        $item['role'] = $formData['role'];
                        $item['roleLabel'] = $this->roleLabel($formData['role']);
                        break;
                    }
                }
                unset($item);
                $this->saveSampleUsers($request, $users);

                $this->addFlash('success', sprintf('User "%s" updated (preview only).', $formData['email']));

                return $this->redirectToRoute('app_admin_users');
            }
        }

        return $this->render('dashboard/admin/users/form.html.twig', [
            ...$this->adminViewContext('users', 'Edit user'),
            'isEdit' => true,
            'userId' => $id,
            'formData' => $formData,
            'errors' => $errors,
        ]);
    }

    #[Route('/users/{id}/toggle-status', name: 'users_toggle_status', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function toggleUserStatus(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_user_status_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $users = $this->loadSampleUsers($request);
        $targetEmail = '';
        $newStatus = 'ACTIVE';
        foreach ($users as &$item) {
            if ($item['id'] === $id) {
                $newStatus = $item['status'] === 'SUSPENDED' ? 'ACTIVE' : 'SUSPENDED';
                $item['status'] = $newStatus;
                $targetEmail = $item['email'];
                break;
            }
        }
        unset($item);

        if ($targetEmail === '') {
            throw $this->createNotFoundException('User not found.');
        }

        $this->saveSampleUsers($request, $users);
        $this->addFlash('success', sprintf('User "%s" is now %s.', $targetEmail, strtolower($newStatus)));

        return $this->redirectToRoute('app_admin_users');
    }

    #[Route('/users/{id}/delete', name: 'users_delete', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function deleteUser(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_user_delete_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $users = $this->loadSampleUsers($request);
        $found = false;
        foreach ($users as &$item) {
            if ($item['id'] === $id) {
                $item['status'] = 'DELETED';
                $found = true;
                break;
            }
        }
        unset($item);

        if (!$found) {
            throw $this->createNotFoundException('User not found.');
        }

        $this->saveSampleUsers($request, $users);
        $this->addFlash('success', 'User marked as deleted (preview only).');

        return $this->redirectToRoute('app_admin_users');
    }

    #[Route('/teacher-verification', name: 'teacher_verifications', methods: ['GET'])]
    public function teacherVerifications(Request $request): Response
    {
        $pending = array_values(array_filter(
            $this->loadSampleTeacherVerifications($request),
            static fn (array $item): bool => ($item['verificationStatus'] ?? '') === 'PENDING',
        ));

        return $this->render('dashboard/admin/teacher_verification/index.html.twig', [
            ...$this->adminViewContext('teacher-verification', 'Teacher verification'),
            'pendingTeachers' => $pending,
        ]);
    }

    #[Route('/teacher-verification/{id}', name: 'teacher_verification_show', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function teacherVerificationShow(string $id, Request $request): Response
    {
        $item = $this->findSampleTeacherVerification($id, $request);

        if ($request->query->getBoolean('download') && $item['proofKind'] === 'PDF') {
            return new Response(
                "MAAK Sample Verification Proof PDF Placeholder\nTeacher: {$item['firstName']} {$item['lastName']}\nUniversity: {$item['university']}\nFile: {$item['proofFilename']}\n",
                Response::HTTP_OK,
                [
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="'.$item['proofFilename'].'.txt"',
                ]
            );
        }

        return $this->render('dashboard/admin/teacher_verification/show.html.twig', [
            ...$this->adminViewContext('teacher-verification', 'Review — '.$item['firstName'].' '.$item['lastName']),
            'item' => $item,
            'rejectReason' => '',
            'rejectError' => null,
        ]);
    }

    #[Route('/teacher-verification/{id}/approve', name: 'teacher_verification_approve', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function approveTeacherVerification(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_verify_approve_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $items = $this->loadSampleTeacherVerifications($request);
        $teacherName = '';
        foreach ($items as &$item) {
            if ($item['id'] === $id) {
                $item['verificationStatus'] = 'VERIFIED';
                $teacherName = $item['firstName'].' '.$item['lastName'];
                break;
            }
        }
        unset($item);

        if ($teacherName === '') {
            throw $this->createNotFoundException('Verification request not found.');
        }

        $this->saveSampleTeacherVerifications($request, $items);
        $this->addFlash('success', sprintf('Teacher "%s" has been approved and verified.', $teacherName));

        return $this->redirectToRoute('app_admin_teacher_verifications');
    }

    #[Route('/teacher-verification/{id}/reject', name: 'teacher_verification_reject', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function rejectTeacherVerification(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_verify_reject_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $item = $this->findSampleTeacherVerification($id, $request);
        $reason = trim($request->request->getString('rejectionReason'));

        if ($reason === '') {
            return $this->render('dashboard/admin/teacher_verification/show.html.twig', [
                ...$this->adminViewContext('teacher-verification', 'Review — '.$item['firstName'].' '.$item['lastName']),
                'item' => $item,
                'rejectReason' => $reason,
                'rejectError' => 'A rejection reason is required.',
            ]);
        }

        $items = $this->loadSampleTeacherVerifications($request);
        foreach ($items as &$entry) {
            if ($entry['id'] === $id) {
                $entry['verificationStatus'] = 'REJECTED';
                $entry['rejectionReason'] = $reason;
                break;
            }
        }
        unset($entry);
        $this->saveSampleTeacherVerifications($request, $items);

        $this->addFlash('warning', sprintf('Verification for "%s %s" was rejected.', $item['firstName'], $item['lastName']));

        return $this->redirectToRoute('app_admin_teacher_verifications');
    }

    #[Route('/courses/pending', name: 'pending_courses', methods: ['GET'])]
    public function pendingCourses(Request $request): Response
    {
        $pending = array_values(array_filter(
            $this->loadSampleModerationCourses($request),
            static fn (array $course): bool => ($course['status'] ?? '') === 'PENDING_REVIEW',
        ));

        return $this->render('dashboard/admin/moderation/index.html.twig', [
            ...$this->adminViewContext('pending-courses', 'Course moderation'),
            'pendingCourses' => $pending,
        ]);
    }

    #[Route('/courses/pending/{id}', name: 'pending_course', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function pendingCourse(string $id, Request $request): Response
    {
        $course = $this->findSampleModerationCourse($id, $request);

        return $this->render('dashboard/admin/moderation/show.html.twig', [
            ...$this->adminViewContext('pending-courses', 'Review — '.$course['title']),
            'course' => $course,
            'changesReason' => '',
            'changesError' => null,
            'rejectReason' => '',
            'rejectError' => null,
        ]);
    }

    #[Route('/courses/pending/{id}/approve', name: 'pending_course_approve', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function approvePendingCourse(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_approve_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $adminName = $this->adminViewContext('pending-courses', 'Course moderation')['displayName'];
        $courses = $this->loadSampleModerationCourses($request);
        $title = '';
        foreach ($courses as &$course) {
            if ($course['id'] === $id) {
                $fromStatus = (string) $course['status'];
                $course['status'] = 'APPROVED';
                array_unshift($course['moderationHistory'], [
                    'fromStatus' => $fromStatus,
                    'toStatus' => 'APPROVED',
                    'action' => 'Approved',
                    'reason' => 'Course meets MAAK academic and audio/video quality standards.',
                    'createdAt' => '2026-12-15 16:25',
                    'adminName' => $adminName,
                ]);
                $title = (string) $course['title'];
                break;
            }
        }
        unset($course);

        if ($title === '') {
            throw $this->createNotFoundException('Course not found.');
        }

        $this->saveSampleModerationCourses($request, $courses);
        $this->addFlash('success', sprintf('Course "%s" has been approved.', $title));

        return $this->redirectToRoute('app_admin_pending_courses');
    }

    #[Route('/courses/pending/{id}/request-changes', name: 'pending_course_request_changes', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function requestChangesPendingCourse(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_changes_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $course = $this->findSampleModerationCourse($id, $request);
        $reason = trim($request->request->getString('reason'));
        if ($reason === '') {
            return $this->render('dashboard/admin/moderation/show.html.twig', [
                ...$this->adminViewContext('pending-courses', 'Review — '.$course['title']),
                'course' => $course,
                'changesReason' => $reason,
                'changesError' => 'Please enter feedback explaining the requested changes.',
                'rejectReason' => '',
                'rejectError' => null,
            ]);
        }

        $adminName = $this->adminViewContext('pending-courses', 'Course moderation')['displayName'];
        $courses = $this->loadSampleModerationCourses($request);
        foreach ($courses as &$item) {
            if ($item['id'] === $id) {
                $fromStatus = (string) $item['status'];
                $item['status'] = 'CHANGES_REQUESTED';
                array_unshift($item['moderationHistory'], [
                    'fromStatus' => $fromStatus,
                    'toStatus' => 'CHANGES_REQUESTED',
                    'action' => 'Changes requested',
                    'reason' => $reason,
                    'createdAt' => '2026-12-15 16:25',
                    'adminName' => $adminName,
                ]);
                break;
            }
        }
        unset($item);

        $this->saveSampleModerationCourses($request, $courses);
        $this->addFlash('warning', sprintf('Changes requested for "%s".', $course['title']));

        return $this->redirectToRoute('app_admin_pending_courses');
    }

    #[Route('/courses/pending/{id}/reject', name: 'pending_course_reject', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function rejectPendingCourse(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_course_reject_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $course = $this->findSampleModerationCourse($id, $request);
        $reason = trim($request->request->getString('reason'));
        if ($reason === '') {
            return $this->render('dashboard/admin/moderation/show.html.twig', [
                ...$this->adminViewContext('pending-courses', 'Review — '.$course['title']),
                'course' => $course,
                'changesReason' => '',
                'changesError' => null,
                'rejectReason' => $reason,
                'rejectError' => 'A rejection reason is required.',
            ]);
        }

        $adminName = $this->adminViewContext('pending-courses', 'Course moderation')['displayName'];
        $courses = $this->loadSampleModerationCourses($request);
        foreach ($courses as &$item) {
            if ($item['id'] === $id) {
                $fromStatus = (string) $item['status'];
                $item['status'] = 'REJECTED';
                array_unshift($item['moderationHistory'], [
                    'fromStatus' => $fromStatus,
                    'toStatus' => 'REJECTED',
                    'action' => 'Rejected',
                    'reason' => $reason,
                    'createdAt' => '2026-12-15 16:25',
                    'adminName' => $adminName,
                ]);
                break;
            }
        }
        unset($item);

        $this->saveSampleModerationCourses($request, $courses);
        $this->addFlash('warning', sprintf('Course "%s" was rejected.', $course['title']));

        return $this->redirectToRoute('app_admin_pending_courses');
    }

    #[Route('/orders-payments', name: 'orders_payments', methods: ['GET'])]
    public function ordersPayments(Request $request): Response
    {
        $status = strtoupper((string) $request->query->get('status', ''));
        $orders = array_values(array_filter(
            $this->loadSampleAdminOrders($request),
            static fn (array $order): bool => $status === '' || ($order['status'] ?? '') === $status,
        ));

        return $this->render('dashboard/admin/orders/index.html.twig', [
            ...$this->adminViewContext('orders-payments', 'Orders & payments'),
            'orders' => $orders,
            'selectedStatus' => $status,
        ]);
    }

    #[Route('/orders-payments/{id}/refund', name: 'orders_payments_refund', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function refundOrder(string $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('admin_order_refund_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $orders = $this->loadSampleAdminOrders($request);
        $reference = '';
        foreach ($orders as &$order) {
            if ($order['id'] === $id) {
                $order['status'] = 'REFUNDED';
                $reference = (string) $order['reference'];
                break;
            }
        }
        unset($order);

        if ($reference === '') {
            throw $this->createNotFoundException('Order not found.');
        }

        $this->saveSampleAdminOrders($request, $orders);
        $this->addFlash('success', sprintf('Order %s has been refunded (preview only).', $reference));

        return $this->redirectToRoute('app_admin_orders_payments');
    }

    #[Route('/subjects', name: 'subjects', methods: ['GET'])]
    public function subjects(Request $request): Response
    {
        return $this->renderTaxonomy('subjects', $request);
    }

    #[Route('/subjects/add', name: 'subjects_add', methods: ['POST'])]
    public function addSubject(Request $request): Response
    {
        return $this->handleTaxonomyAdd('subjects', $request);
    }

    #[Route('/subjects/{id}/edit', name: 'subjects_edit', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function editSubject(string $id, Request $request): Response
    {
        return $this->handleTaxonomyEdit('subjects', $id, $request);
    }

    #[Route('/subjects/{id}/toggle', name: 'subjects_toggle', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function toggleSubject(string $id, Request $request): Response
    {
        return $this->handleTaxonomyToggle('subjects', $id, $request);
    }

    #[Route('/subjects/{id}/move', name: 'subjects_move', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function moveSubject(string $id, Request $request): Response
    {
        return $this->handleTaxonomyMove('subjects', $id, $request);
    }

    #[Route('/school-levels', name: 'school_levels', methods: ['GET'])]
    public function schoolLevels(Request $request): Response
    {
        return $this->renderTaxonomy('school-levels', $request);
    }

    #[Route('/school-levels/add', name: 'school_levels_add', methods: ['POST'])]
    public function addSchoolLevel(Request $request): Response
    {
        return $this->handleTaxonomyAdd('school-levels', $request);
    }

    #[Route('/school-levels/{id}/edit', name: 'school_levels_edit', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function editSchoolLevel(string $id, Request $request): Response
    {
        return $this->handleTaxonomyEdit('school-levels', $id, $request);
    }

    #[Route('/school-levels/{id}/toggle', name: 'school_levels_toggle', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function toggleSchoolLevel(string $id, Request $request): Response
    {
        return $this->handleTaxonomyToggle('school-levels', $id, $request);
    }

    #[Route('/school-levels/{id}/move', name: 'school_levels_move', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['POST'])]
    public function moveSchoolLevel(string $id, Request $request): Response
    {
        return $this->handleTaxonomyMove('school-levels', $id, $request);
    }

    #[Route('/audit-logs', name: 'audit_logs', methods: ['GET'])]
    public function auditLogs(Request $request): Response
    {
        $allLogs = $this->sampleAuditLogs();
        $selectedAction = strtoupper(trim((string) $request->query->get('action', '')));
        $availableActions = array_values(array_unique(array_column($allLogs, 'action')));
        sort($availableActions);

        $logs = array_values(array_filter(
            $allLogs,
            static fn (array $log): bool => $selectedAction === '' || $log['action'] === $selectedAction,
        ));

        return $this->render('dashboard/admin/audit_logs/index.html.twig', [
            ...$this->adminViewContext('audit-logs', 'Audit logs'),
            'logs' => $logs,
            'availableActions' => $availableActions,
            'selectedAction' => $selectedAction,
        ]);
    }

    #[Route('/settings', name: 'settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        $settings = $this->loadSampleSettings($request);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_settings', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $submitted = $request->request->all('settings');
            foreach ($settings as &$entry) {
                $key = $entry['key'];
                if (array_key_exists($key, $submitted) && is_string($submitted[$key])) {
                    $entry['value'] = trim($submitted[$key]);
                }
            }
            unset($entry);

            $newKey = trim($request->request->getString('newKey'));
            $newValue = trim($request->request->getString('newValue'));
            if ($newKey !== '') {
                $normalizedKey = preg_replace('/[^a-z0-9_]+/', '_', strtolower($newKey)) ?? $newKey;
                $settings[] = [
                    'key' => trim($normalizedKey, '_'),
                    'value' => $newValue,
                    'description' => 'Custom setting',
                ];
            }

            $this->saveSampleSettings($request, $settings);
            $this->addFlash('success', 'Platform settings updated (preview only).');

            return $this->redirectToRoute('app_admin_settings');
        }

        return $this->render('dashboard/admin/settings/index.html.twig', [
            ...$this->adminViewContext('settings', 'Settings'),
            'settings' => $settings,
        ]);
    }

    #[Route('/{section}', name: 'section', requirements: ['section' => 'courses|notifications'], methods: ['GET'])]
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

    /** @return list<array<string, string>> */
    private function loadSampleUsers(Request $request): array
    {
        $default = $this->sampleUsers();
        if (!$request->hasSession()) {
            return $default;
        }

        /** @var list<array<string, string>> $stored */
        $stored = $request->getSession()->get('admin_sample_users', $default);

        return $stored;
    }

    /** @param list<array<string, string>> $users */
    private function saveSampleUsers(Request $request, array $users): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set('admin_sample_users', $users);
        }
    }

    /** @return array<string, string> */
    private function findSampleUser(string $id, Request $request): array
    {
        foreach ($this->loadSampleUsers($request) as $userItem) {
            if ($userItem['id'] === $id) {
                return $userItem;
            }
        }

        throw $this->createNotFoundException('User not found.');
    }

    /**
     * Sample users using class-diagram fields until User repository queries are wired.
     *
     * @return list<array<string, string>>
     */
    private function sampleUsers(): array
    {
        return [
            [
                'id' => 'usr-1',
                'firstName' => 'Amira',
                'lastName' => 'Ben Salem',
                'email' => 'amira.bensalem@maak.tn',
                'role' => 'ROLE_TEACHER',
                'roleLabel' => 'Teacher',
                'status' => 'ACTIVE',
                'createdAt' => '2026-10-12',
            ],
            [
                'id' => 'usr-2',
                'firstName' => 'Amel',
                'lastName' => 'Ben Youssef',
                'email' => 'amel.benyoussef@example.com',
                'role' => 'ROLE_PARENT',
                'roleLabel' => 'Parent',
                'status' => 'ACTIVE',
                'createdAt' => '2026-11-03',
            ],
            [
                'id' => 'usr-3',
                'firstName' => 'Yassine',
                'lastName' => 'Trabelsi',
                'email' => 'yassine.trabelsi@maak.tn',
                'role' => 'ROLE_TEACHER',
                'roleLabel' => 'Teacher',
                'status' => 'PENDING_VERIFICATION',
                'createdAt' => '2026-11-28',
            ],
            [
                'id' => 'usr-4',
                'firstName' => 'Karim',
                'lastName' => 'Gharbi',
                'email' => 'karim.gharbi@example.com',
                'role' => 'ROLE_PARENT',
                'roleLabel' => 'Parent',
                'status' => 'SUSPENDED',
                'createdAt' => '2026-12-01',
            ],
            [
                'id' => 'usr-5',
                'firstName' => 'Nadia',
                'lastName' => 'Khelifi',
                'email' => 'nadia.khelifi@maak.tn',
                'role' => 'ROLE_ADMIN',
                'roleLabel' => 'Admin',
                'status' => 'ACTIVE',
                'createdAt' => '2026-09-15',
            ],
        ];
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function validateUserForm(Request $request, bool $isEdit): array
    {
        $firstName = trim($request->request->getString('firstName'));
        $lastName = trim($request->request->getString('lastName'));
        $email = strtolower(trim($request->request->getString('email')));
        $role = $request->request->getString('role');
        $temporaryPassword = $request->request->getString('temporaryPassword');

        $formData = [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $email,
            'role' => $role,
        ];
        $errors = [];

        if ($firstName === '') {
            $errors['firstName'] = 'First name is required.';
        }

        if ($lastName === '') {
            $errors['lastName'] = 'Last name is required.';
        }

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter a valid email address.';
        }

        if (!in_array($role, ['ROLE_PARENT', 'ROLE_TEACHER', 'ROLE_ADMIN'], true)) {
            $errors['role'] = 'Please select a valid role.';
        }

        if (!$isEdit || $temporaryPassword !== '') {
            if (mb_strlen($temporaryPassword) < 8) {
                $errors['temporaryPassword'] = 'Temporary password must be at least 8 characters.';
            }
        }

        return [$formData, $errors];
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            'ROLE_ADMIN' => 'Admin',
            'ROLE_TEACHER' => 'Teacher',
            default => 'Parent',
        };
    }

    /** @return list<array<string, mixed>> */
    private function loadSampleTeacherVerifications(Request $request): array
    {
        $default = $this->sampleTeacherVerifications();
        if (!$request->hasSession()) {
            return $default;
        }

        /** @var list<array<string, mixed>> $stored */
        $stored = $request->getSession()->get('admin_teacher_verifications', $default);

        return $stored;
    }

    /** @param list<array<string, mixed>> $items */
    private function saveSampleTeacherVerifications(Request $request, array $items): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set('admin_teacher_verifications', $items);
        }
    }

    /** @return array<string, mixed> */
    private function findSampleTeacherVerification(string $id, Request $request): array
    {
        foreach ($this->loadSampleTeacherVerifications($request) as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        throw $this->createNotFoundException('Teacher verification request not found.');
    }

    /**
     * Sample pending teacher verifications using TeacherProfile class-diagram fields.
     *
     * @return list<array<string, mixed>>
     */
    private function sampleTeacherVerifications(): array
    {
        return [
            [
                'id' => 'tv-1',
                'firstName' => 'Yassine',
                'lastName' => 'Trabelsi',
                'email' => 'yassine.trabelsi@maak.tn',
                'phone' => '+216 25 111 222',
                'university' => 'National Engineering School of Tunis',
                'fieldOfStudy' => 'Physics & Chemistry',
                'studyYear' => 5,
                'academicDegree' => 'Engineering diploma',
                'bio' => 'Engineering student connecting science to everyday life through clear explanations and practical examples.',
                'submittedAt' => '2026-12-13',
                'verificationStatus' => 'PENDING',
                'proofKind' => 'IMAGE',
                'proofFile' => 'images/maak/course-science.jpg',
                'proofFilename' => 'student-id-card-yassine.jpg',
            ],
            [
                'id' => 'tv-2',
                'firstName' => 'Meriem',
                'lastName' => 'Khelifi',
                'email' => 'meriem.khelifi@maak.tn',
                'phone' => '+216 29 444 888',
                'university' => 'University of Tunis El Manar',
                'fieldOfStudy' => 'Mathematics',
                'studyYear' => 4,
                'academicDegree' => 'Master’s degree',
                'bio' => 'Master’s student helping preparatory learners build strong problem-solving habits.',
                'submittedAt' => '2026-12-14',
                'verificationStatus' => 'PENDING',
                'proofKind' => 'PDF',
                'proofFile' => 'enrollment-certificate-meriem.pdf',
                'proofFilename' => 'enrollment-certificate-meriem.pdf',
            ],
            [
                'id' => 'tv-3',
                'firstName' => 'Skander',
                'lastName' => 'Bouazizi',
                'email' => 'skander.bouazizi@maak.tn',
                'phone' => '+216 21 777 999',
                'university' => 'University of Carthage',
                'fieldOfStudy' => 'Computer Science',
                'studyYear' => 3,
                'academicDegree' => 'Bachelor’s degree',
                'bio' => 'Computer science student teaching algorithmic thinking and Python basics.',
                'submittedAt' => '2026-12-15',
                'verificationStatus' => 'PENDING',
                'proofKind' => 'IMAGE',
                'proofFile' => 'images/maak/course-math.jpg',
                'proofFilename' => 'university-badge-skander.jpg',
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function loadSampleModerationCourses(Request $request): array
    {
        $default = $this->sampleModerationCourses();
        if (!$request->hasSession()) {
            return $default;
        }

        /** @var list<array<string, mixed>> $stored */
        $stored = $request->getSession()->get('admin_moderation_courses', $default);

        return $stored;
    }

    /** @param list<array<string, mixed>> $courses */
    private function saveSampleModerationCourses(Request $request, array $courses): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set('admin_moderation_courses', $courses);
        }
    }

    /** @return array<string, mixed> */
    private function findSampleModerationCourse(string $id, Request $request): array
    {
        foreach ($this->loadSampleModerationCourses($request) as $course) {
            if ($course['id'] === $id) {
                return $course;
            }
        }

        throw $this->createNotFoundException('Pending course not found.');
    }

    /**
     * Sample courses in PENDING_REVIEW with full curriculum and moderation history.
     *
     * @return list<array<string, mixed>>
     */
    private function sampleModerationCourses(): array
    {
        return [
            [
                'id' => 'trigonometry-bootcamp',
                'title' => 'Trigonometry Bootcamp for Exam Prep',
                'shortDescription' => 'Master sine, cosine, and tangent with clear visual triangles and exam-ready exercises.',
                'description' => 'This course guides Middle school (Grades 7-9) learners from basic right-triangle ratios to solving equations and exam problems step by step, supported by downloadable revision sheets.',
                'teacherName' => 'Amira Ben Salem',
                'teacherUniversity' => 'University of Tunis El Manar',
                'subject' => 'Mathematics',
                'schoolLevels' => ['Middle school (Grades 7-9)'],
                'language' => 'French',
                'price' => 30,
                'currency' => 'TND',
                'lessonCount' => 4,
                'submittedAt' => '2026-12-14',
                'status' => 'PENDING_REVIEW',
                'objectives' => [
                    'Apply sine, cosine, and tangent ratios accurately',
                    'Convert between degrees and radians with confidence',
                    'Solve standard middle school exam trigonometry problems',
                ],
                'prerequisites' => [
                    'Pythagorean theorem',
                    'Basic algebraic equation solving',
                ],
                'sections' => [
                    [
                        'title' => 'Foundations of right triangles',
                        'lessons' => [
                            ['title' => 'Course overview & triangle vocabulary', 'kind' => 'VIDEO', 'duration' => '06:15', 'isFreePreview' => true],
                            ['title' => 'Sine, cosine, and tangent ratios', 'kind' => 'VIDEO', 'duration' => '14:40', 'isFreePreview' => false],
                        ],
                    ],
                    [
                        'title' => 'Worked examples & exam practice',
                        'lessons' => [
                            ['title' => 'Step-by-step worked problems', 'kind' => 'VIDEO', 'duration' => '17:20', 'isFreePreview' => false],
                            ['title' => 'Trigonometry formula & practice sheet', 'kind' => 'DOCUMENT', 'duration' => '10 min', 'isFreePreview' => false],
                        ],
                    ],
                ],
                'moderationHistory' => [
                    [
                        'fromStatus' => 'CHANGES_REQUESTED',
                        'toStatus' => 'PENDING_REVIEW',
                        'action' => 'Resubmitted for review',
                        'reason' => 'Added the step-by-step worked problems video in Section 2 and marked Lesson 1 as Free preview.',
                        'createdAt' => '2026-12-14 15:10',
                        'adminName' => 'Amira Ben Salem (Teacher)',
                    ],
                    [
                        'fromStatus' => 'PENDING_REVIEW',
                        'toStatus' => 'CHANGES_REQUESTED',
                        'action' => 'Changes requested',
                        'reason' => 'Please add a worked-examples video in Section 2 and mark an introductory lesson as Free preview.',
                        'createdAt' => '2026-12-12 11:20',
                        'adminName' => 'Nadia Khelifi',
                    ],
                    [
                        'fromStatus' => 'DRAFT',
                        'toStatus' => 'PENDING_REVIEW',
                        'action' => 'Submitted for review',
                        'reason' => 'Initial course submission.',
                        'createdAt' => '2026-12-11 09:05',
                        'adminName' => 'Amira Ben Salem (Teacher)',
                    ],
                ],
            ],
            [
                'id' => 'organic-chemistry-intro',
                'title' => 'Organic Chemistry: Hydrocarbons & Reactions',
                'shortDescription' => 'Clear introduction to alkanes, alkenes, functional groups, and balancing organic reactions.',
                'description' => 'Designed for Middle school (Grades 7-9) students preparing for chemistry lessons, with visual molecule diagrams and guided nomenclature drills.',
                'teacherName' => 'Yassine Trabelsi',
                'teacherUniversity' => 'National Engineering School of Tunis',
                'subject' => 'Chemistry',
                'schoolLevels' => ['Middle school (Grades 7-9)'],
                'language' => 'Arabic',
                'price' => 32,
                'currency' => 'TND',
                'lessonCount' => 3,
                'submittedAt' => '2026-12-15',
                'status' => 'PENDING_REVIEW',
                'objectives' => [
                    'Name common hydrocarbons using IUPAC rules',
                    'Identify major organic functional groups',
                    'Balance combustion and addition reactions',
                ],
                'prerequisites' => [
                    'Atomic structure and covalent bonding basics',
                ],
                'sections' => [
                    [
                        'title' => 'Carbon chains & nomenclature',
                        'lessons' => [
                            ['title' => 'Introduction to carbon bonding', 'kind' => 'VIDEO', 'duration' => '09:30', 'isFreePreview' => true],
                            ['title' => 'Alkanes and alkenes naming guide', 'kind' => 'VIDEO', 'duration' => '16:10', 'isFreePreview' => false],
                            ['title' => 'Nomenclature exercises PDF', 'kind' => 'DOCUMENT', 'duration' => '12 min', 'isFreePreview' => false],
                        ],
                    ],
                ],
                'moderationHistory' => [
                    [
                        'fromStatus' => 'DRAFT',
                        'toStatus' => 'PENDING_REVIEW',
                        'action' => 'Submitted for review',
                        'reason' => 'First submission for moderation.',
                        'createdAt' => '2026-12-15 10:00',
                        'adminName' => 'Yassine Trabelsi (Teacher)',
                    ],
                ],
            ],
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

    /** @return array<string, string> */
    private function taxonomyConfig(string $type): array
    {
        if ($type === 'subjects') {
            return [
                'sessionKey' => 'admin_taxonomy_subjects',
                'title' => 'Subjects',
                'eyebrow' => 'Catalogue taxonomy',
                'label' => 'Subject',
                'placeholder' => 'Geography',
                'csrfPrefix' => 'admin_subjects',
                'listRoute' => 'app_admin_subjects',
                'addRoute' => 'app_admin_subjects_add',
                'editRoute' => 'app_admin_subjects_edit',
                'toggleRoute' => 'app_admin_subjects_toggle',
                'moveRoute' => 'app_admin_subjects_move',
            ];
        }

        return [
            'sessionKey' => 'admin_taxonomy_school_levels',
            'title' => 'School levels',
            'eyebrow' => 'Catalogue taxonomy',
            'label' => 'School level',
            'placeholder' => 'Primary (Grades 1-6)',
            'csrfPrefix' => 'admin_school_levels',
            'listRoute' => 'app_admin_school_levels',
            'addRoute' => 'app_admin_school_levels_add',
            'editRoute' => 'app_admin_school_levels_edit',
            'toggleRoute' => 'app_admin_school_levels_toggle',
            'moveRoute' => 'app_admin_school_levels_move',
        ];
    }

    private function renderTaxonomy(string $type, Request $request): Response
    {
        $cfg = $this->taxonomyConfig($type);

        return $this->render('dashboard/admin/taxonomy/index.html.twig', [
            ...$this->adminViewContext($type, $cfg['title']),
            'taxonomyTitle' => $cfg['title'],
            'taxonomyEyebrow' => $cfg['eyebrow'],
            'itemLabel' => $cfg['label'],
            'samplePlaceholder' => $cfg['placeholder'],
            'csrfPrefix' => $cfg['csrfPrefix'],
            'addRoute' => $cfg['addRoute'],
            'editRoute' => $cfg['editRoute'],
            'toggleRoute' => $cfg['toggleRoute'],
            'moveRoute' => $cfg['moveRoute'],
            'items' => $this->loadTaxonomyItems($type, $request),
        ]);
    }

    private function handleTaxonomyAdd(string $type, Request $request): Response
    {
        $cfg = $this->taxonomyConfig($type);
        if (!$this->isCsrfTokenValid($cfg['csrfPrefix'].'_add', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $name = trim($request->request->getString('name'));
        $code = strtoupper(trim($request->request->getString('code')));
        if ($name === '') {
            $this->addFlash('error', $cfg['label'].' name is required.');

            return $this->redirectToRoute($cfg['listRoute']);
        }

        if ($code === '') {
            $code = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $name) ?? $name);
        }

        $items = $this->loadTaxonomyItems($type, $request);
        $items[] = [
            'id' => 'tax-'.bin2hex(random_bytes(3)),
            'name' => $name,
            'code' => trim($code, '_'),
            'isActive' => true,
        ];
        $this->saveTaxonomyItems($type, $request, $items);

        $this->addFlash('success', sprintf('%s "%s" added.', $cfg['label'], $name));

        return $this->redirectToRoute($cfg['listRoute']);
    }

    private function handleTaxonomyEdit(string $type, string $id, Request $request): Response
    {
        $cfg = $this->taxonomyConfig($type);
        if (!$this->isCsrfTokenValid($cfg['csrfPrefix'].'_edit_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $name = trim($request->request->getString('name'));
        $code = strtoupper(trim($request->request->getString('code')));
        if ($name === '') {
            $this->addFlash('error', $cfg['label'].' name is required.');

            return $this->redirectToRoute($cfg['listRoute']);
        }

        $items = $this->loadTaxonomyItems($type, $request);
        foreach ($items as &$item) {
            if ($item['id'] === $id) {
                $item['name'] = $name;
                if ($code !== '') {
                    $item['code'] = $code;
                }
                break;
            }
        }
        unset($item);
        $this->saveTaxonomyItems($type, $request, $items);

        $this->addFlash('success', sprintf('%s updated to "%s".', $cfg['label'], $name));

        return $this->redirectToRoute($cfg['listRoute']);
    }

    private function handleTaxonomyToggle(string $type, string $id, Request $request): Response
    {
        $cfg = $this->taxonomyConfig($type);
        if (!$this->isCsrfTokenValid($cfg['csrfPrefix'].'_toggle_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $items = $this->loadTaxonomyItems($type, $request);
        foreach ($items as &$item) {
            if ($item['id'] === $id) {
                $item['isActive'] = !$item['isActive'];
                break;
            }
        }
        unset($item);
        $this->saveTaxonomyItems($type, $request, $items);

        $this->addFlash('success', $cfg['label'].' status updated.');

        return $this->redirectToRoute($cfg['listRoute']);
    }

    private function handleTaxonomyMove(string $type, string $id, Request $request): Response
    {
        $cfg = $this->taxonomyConfig($type);
        if (!$this->isCsrfTokenValid($cfg['csrfPrefix'].'_move_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $direction = $request->request->getString('direction', 'up');
        $items = $this->loadTaxonomyItems($type, $request);
        foreach ($items as $index => $item) {
            if ($item['id'] === $id) {
                $target = $direction === 'down' ? $index + 1 : $index - 1;
                if (isset($items[$target])) {
                    [$items[$index], $items[$target]] = [$items[$target], $items[$index]];
                }
                break;
            }
        }
        $this->saveTaxonomyItems($type, $request, array_values($items));

        $this->addFlash('success', $cfg['label'].' order updated.');

        return $this->redirectToRoute($cfg['listRoute']);
    }

    /** @return list<array<string, mixed>> */
    private function loadTaxonomyItems(string $type, Request $request): array
    {
        $default = $type === 'subjects' ? $this->sampleSubjects() : $this->sampleSchoolLevels();
        if (!$request->hasSession()) {
            return $default;
        }

        $key = $this->taxonomyConfig($type)['sessionKey'];
        /** @var list<array<string, mixed>> $stored */
        $stored = $request->getSession()->get($key, $default);

        return $stored;
    }

    /** @param list<array<string, mixed>> $items */
    private function saveTaxonomyItems(string $type, Request $request, array $items): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set($this->taxonomyConfig($type)['sessionKey'], $items);
        }
    }

    /** @return list<array<string, mixed>> */
    private function sampleSubjects(): array
    {
        return [
            ['id' => 'sub-1', 'name' => 'Mathematics', 'code' => 'MATH', 'isActive' => true],
            ['id' => 'sub-2', 'name' => 'Physics', 'code' => 'PHYS', 'isActive' => true],
            ['id' => 'sub-3', 'name' => 'Chemistry', 'code' => 'CHEM', 'isActive' => true],
            ['id' => 'sub-4', 'name' => 'Biology', 'code' => 'BIO', 'isActive' => true],
            ['id' => 'sub-5', 'name' => 'English', 'code' => 'ENG', 'isActive' => true],
            ['id' => 'sub-6', 'name' => 'French', 'code' => 'FR', 'isActive' => true],
            ['id' => 'sub-7', 'name' => 'Computer Science', 'code' => 'CS', 'isActive' => true],
            ['id' => 'sub-8', 'name' => 'Philosophy', 'code' => 'PHIL', 'isActive' => false],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function sampleSchoolLevels(): array
    {
        return [
            ['id' => 'lvl-1', 'name' => 'Primary (Grades 1-6)', 'code' => 'PRIMARY_1_6', 'isActive' => true],
            ['id' => 'lvl-2', 'name' => 'Middle school (Grades 7-9)', 'code' => 'MIDDLE_7_9', 'isActive' => true],
        ];
    }

    /** @return list<array<string, string>> */
    private function sampleAuditLogs(): array
    {
        return [
            [
                'createdAt' => '2026-12-15 15:42',
                'actorName' => 'Nadia Khelifi',
                'actorEmail' => 'nadia.khelifi@maak.tn',
                'action' => 'COURSE_APPROVED',
                'entity' => 'Course #algebra-essentials',
                'ipAddress' => '197.14.82.19',
            ],
            [
                'createdAt' => '2026-12-15 14:15',
                'actorName' => 'Nadia Khelifi',
                'actorEmail' => 'nadia.khelifi@maak.tn',
                'action' => 'TEACHER_VERIFIED',
                'entity' => 'TeacherProfile #amira',
                'ipAddress' => '197.14.82.19',
            ],
            [
                'createdAt' => '2026-12-14 18:05',
                'actorName' => 'Nadia Khelifi',
                'actorEmail' => 'nadia.khelifi@maak.tn',
                'action' => 'ORDER_REFUNDED',
                'entity' => 'Order #ORD-2026-100',
                'ipAddress' => '197.14.82.19',
            ],
            [
                'createdAt' => '2026-12-13 11:20',
                'actorName' => 'Nadia Khelifi',
                'actorEmail' => 'nadia.khelifi@maak.tn',
                'action' => 'COURSE_CHANGES_REQUESTED',
                'entity' => 'Course #trigonometry-bootcamp',
                'ipAddress' => '41.224.19.4',
            ],
            [
                'createdAt' => '2026-12-12 09:48',
                'actorName' => 'Nadia Khelifi',
                'actorEmail' => 'nadia.khelifi@maak.tn',
                'action' => 'USER_SUSPENDED',
                'entity' => 'User #usr-4 (karim.gharbi@example.com)',
                'ipAddress' => '41.224.19.4',
            ],
            [
                'createdAt' => '2026-12-10 16:30',
                'actorName' => 'Nadia Khelifi',
                'actorEmail' => 'nadia.khelifi@maak.tn',
                'action' => 'SETTINGS_UPDATED',
                'entity' => 'PlatformSetting #commission_rate_percent',
                'ipAddress' => '41.224.19.4',
            ],
        ];
    }

    /** @return list<array<string, string>> */
    private function loadSampleSettings(Request $request): array
    {
        $default = $this->sampleSettings();
        if (!$request->hasSession()) {
            return $default;
        }

        /** @var list<array<string, string>> $stored */
        $stored = $request->getSession()->get('admin_platform_settings', $default);

        return $stored;
    }

    /** @param list<array<string, string>> $settings */
    private function saveSampleSettings(Request $request, array $settings): void
    {
        if ($request->hasSession()) {
            $request->getSession()->set('admin_platform_settings', $settings);
        }
    }

    /** @return list<array<string, string>> */
    private function sampleSettings(): array
    {
        return [
            ['key' => 'platform_name', 'value' => 'MAAK', 'description' => 'Public marketplace brand name'],
            ['key' => 'support_email', 'value' => 'hello@maak.tn', 'description' => 'Contact address shown in footer and emails'],
            ['key' => 'default_currency', 'value' => 'TND', 'description' => 'Default currency for course pricing and orders'],
            ['key' => 'max_students_per_parent', 'value' => '3', 'description' => 'Maximum active child profiles per parent account'],
            ['key' => 'commission_rate_percent', 'value' => '15', 'description' => 'Platform fee percentage applied to course sales'],
            ['key' => 'maintenance_mode', 'value' => 'false', 'description' => 'Set to true to pause public marketplace access'],
        ];
    }
}
