<?php

namespace App\Controller;

use App\Entity\ParentProfile;
use App\Entity\User;
use App\Enum\UserRole;
use App\Repository\EnrollmentRepository;
use App\Repository\OrderRepository;
use App\Repository\ParentProfileRepository;
use App\Service\TeacherStatsProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(UserRole::ROLE_PARENT->value)]
#[Route('/parent', name: 'app_parent_')]
final class ParentDashboardController extends AbstractController
{
    public function __construct(
        private readonly ParentProfileRepository $profiles,
        private readonly EnrollmentRepository $enrollments,
        private readonly OrderRepository $orders,
        private readonly TeacherStatsProvider $statsProvider,
    ) {}

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderPage('dashboard');
    }

    #[Route('/{section}', name: 'section', requirements: ['section' => 'children|courses|orders|notifications|profile|settings'], methods: ['GET'])]
    public function section(string $section): Response
    {
        return $this->renderPage($section);
    }

    #[Route('/children/{id}', name: 'child', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function child(string $id): Response
    {
        return $this->renderPage('child', ['childId' => $id]);
    }

    /** @param array<string, mixed> $extra */
    private function renderPage(string $section, array $extra = []): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findOneBy(['user' => $user]);
        $name = $profile instanceof ParentProfile
            ? trim(($profile->getFirstName() ?? '').' '.($profile->getLastName() ?? ''))
            : '';

        // Courses the family has bought (one Enrollment per paid course).
        $courses = [];
        $orderRows = [];
        if ($profile instanceof ParentProfile) {
            foreach ($this->enrollments->findForParent($profile) as $enrollment) {
                $course = $enrollment->getCourse();
                if ($course !== null) {
                    $courses[] = $this->statsProvider->formatPublicCourse($course);
                }
            }

            foreach ($this->orders->findForParent($profile) as $order) {
                $item = $order->getItems()->first();
                $orderRows[] = [
                    'reference' => $order->getReference(),
                    'courseTitle' => $item ? $item->getCourseTitle() : '',
                    'courseId' => $item ? $item->getCourse()?->getId() : null,
                    'amount' => $order->getAmountFormatted(),
                    'currency' => $order->getCurrency(),
                    'status' => $order->getStatus()->value,
                    'date' => $order->getCreatedAt(),
                ];
            }
        }

        return $this->render('dashboard/parent/index.html.twig', [
            'section' => $section,
            'sectionTitle' => ucfirst(str_replace('-', ' ', $section)),
            'profile' => $profile,
            'displayName' => $name !== '' ? $name : $user->getUserIdentifier(),
            'initial' => strtoupper(substr($name !== '' ? $name : $user->getUserIdentifier(), 0, 1)),
            'courses' => $courses,
            'orders' => $orderRows,
            ...$extra,
        ]);
    }
}