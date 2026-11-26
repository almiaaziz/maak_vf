<?php

namespace App\Controller;

use App\Entity\AdminProfile;
use App\Entity\User;
use App\Enum\UserRole;
use App\Repository\AdminProfileRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(UserRole::ROLE_ADMIN->value)]
#[Route('/admin', name: 'app_admin_')]
final class AdminDashboardController extends AbstractController
{
    public function __construct(private readonly AdminProfileRepository $profiles) {}

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderPage('dashboard');
    }

    #[Route('/courses/pending', name: 'pending_courses', methods: ['GET'])]
    public function pendingCourses(): Response
    {
        return $this->renderPage('pending-courses');
    }

    #[Route('/courses/pending/{id}', name: 'pending_course', requirements: ['id' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function pendingCourse(string $id): Response
    {
        return $this->renderPage('pending-course', ['courseId' => $id]);
    }

    #[Route('/{section}', name: 'section', requirements: ['section' => 'audit-logs|categories|courses|orders|payments|reports|school-levels|settings|subjects|users'], methods: ['GET'])]
    public function section(string $section): Response
    {
        return $this->renderPage($section);
    }

    /** @param array<string, mixed> $extra */
    private function renderPage(string $section, array $extra = []): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findOneBy(['user' => $user]);
        $name = $profile instanceof AdminProfile ? trim((string) $profile->getDisplayName()) : '';
        $displayName = $name !== '' ? $name : $user->getUserIdentifier();

        return $this->render('dashboard/admin/index.html.twig', [
            'section' => $section,
            'sectionTitle' => ucfirst(str_replace('-', ' ', $section)),
            'profile' => $profile,
            'displayName' => $displayName,
            'initial' => strtoupper(substr($displayName, 0, 1)),
            ...$extra,
        ]);
    }
}
