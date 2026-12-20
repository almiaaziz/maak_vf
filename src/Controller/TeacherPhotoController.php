<?php

namespace App\Controller;

use App\Entity\TeacherProfile;
use App\Repository\TeacherProfileRepository;
use App\Service\TeacherProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Streams optional teacher profile photos stored outside the public web root.
 * Lives under /teachers so it matches the existing PUBLIC_ACCESS rule in security.yaml.
 */
final class TeacherPhotoController extends AbstractController
{
    #[Route(
        '/teachers/{id}/photo/{photoKey}',
        name: 'app_teacher_photo',
        requirements: ['id' => '\d+', 'photoKey' => '[A-Za-z0-9._-]+'],
        methods: ['GET'],
    )]
    public function show(
        int $id,
        string $photoKey,
        TeacherProfileRepository $profiles,
        TeacherProfileManager $profileManager,
    ): BinaryFileResponse {
        $teacher = $profiles->find($id);
        if (!$teacher instanceof TeacherProfile) {
            throw $this->createNotFoundException('Teacher photo not found.');
        }

        $storedKey = $teacher->getPhotoKey();
        if ($storedKey === null || $storedKey === '' || basename($storedKey) !== $photoKey) {
            throw $this->createNotFoundException('Teacher photo not found.');
        }

        $path = $profileManager->getPhotoPath($storedKey);
        if ($path === null) {
            throw $this->createNotFoundException('Teacher photo not found.');
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, basename($path));
        $response->headers->set('Content-Type', $profileManager->guessPhotoMimeType($path));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setPublic();
        $response->setMaxAge(604800);

        return $response;
    }
}
