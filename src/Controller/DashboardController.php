<?php

namespace App\Controller;

use App\Enum\UserRole;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class DashboardController extends AbstractController
{
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function index(): Response
    {
        if ($this->isGranted(UserRole::ROLE_ADMIN->value)) {
            return $this->redirectToRoute('app_admin_dashboard');
        }

        if ($this->isGranted(UserRole::ROLE_TEACHER->value)) {
            return $this->redirectToRoute('app_teacher_dashboard');
        }

        if ($this->isGranted(UserRole::ROLE_PARENT->value)) {
            return $this->redirectToRoute('app_parent_dashboard');
        }

        throw $this->createAccessDeniedException('No dashboard is assigned to this account.');
    }
}
