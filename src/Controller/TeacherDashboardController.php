<?php

namespace App\Controller;

use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\UserRole;
use App\Repository\TeacherProfileRepository;
use App\Service\MarketplaceCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(UserRole::ROLE_TEACHER->value)]
#[Route('/teacher', name: 'app_teacher_')]
final class TeacherDashboardController extends AbstractController
{
    public function __construct(
        private readonly TeacherProfileRepository $profiles,
        private readonly MarketplaceCatalog $catalog,
    ) {}

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderPage('dashboard');
    }

    #[Route('/{section}', name: 'section', requirements: ['section' => 'courses|notifications|profile|sales|students|settings'], methods: ['GET'])]
    public function section(string $section): Response
    {
        return $this->renderPage($section);
    }

    #[Route('/courses/new', name: 'course_new', methods: ['GET', 'POST'])]
    public function newCourse(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('course_new', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $this->addFlash('success', 'Draft received. Course persistence is not implemented yet.');
            return $this->redirectToRoute('app_teacher_course_new');
        }

        return $this->render('dashboard/course_new.html.twig');
    }

    /** @param array<string, mixed> $extra */
    private function renderPage(string $section, array $extra = []): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findOneBy(['user' => $user]);
        $name = $profile instanceof TeacherProfile
            ? trim(($profile->getFirstName() ?? '').' '.($profile->getLastName() ?? ''))
            : '';
        $courses = array_values(array_filter(
            $this->catalog->all(),
            static fn (array $course): bool => ($course['teacherId'] ?? null) === 'amira',
        ));

        return $this->render('dashboard/teacher/index.html.twig', [
            'section' => $section,
            'sectionTitle' => ucfirst(str_replace('-', ' ', $section)),
            'profile' => $profile,
            'displayName' => $name !== '' ? $name : $user->getUserIdentifier(),
            'initial' => strtoupper(substr($name !== '' ? $name : $user->getUserIdentifier(), 0, 1)),
            'courses' => $courses,
            ...$extra,
        ]);
    }
}
