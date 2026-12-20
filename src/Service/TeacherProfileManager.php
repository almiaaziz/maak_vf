<?php

namespace App\Service;

use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Repository\TeacherProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class TeacherProfileManager
{
    public const MAX_PHOTO_SIZE_BYTES = 2 * 1024 * 1024;

    private const ALLOWED_PHOTO_MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeacherProfileRepository $profiles,
        private ValidatorInterface $validator,
        private Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%/storage/teacher_photos')]
        private string $photoDirectory,
    ) {}

    public function getOrCreateForUser(User $user): TeacherProfile
    {
        $profile = $this->profiles->findOneBy(['user' => $user]);
        if ($profile instanceof TeacherProfile) {
            return $profile;
        }

        $profile = new TeacherProfile();
        $profile->setUser($user);
        $profile->setFirstName('');
        $profile->setLastName('');
        $profile->setUniversity('');
        $profile->setFieldOfStudy('');
        $profile->setAcademicDegree('');
        $profile->setPhone('');

        return $profile;
    }

    public function save(TeacherProfile $profile, ?UploadedFile $photo = null, bool $removePhoto = false): void
    {
        if ($photo instanceof UploadedFile) {
            $newKey = $this->storePhoto($photo, $profile->getPhotoKey());
            $profile->setPhotoKey($newKey);
        } elseif ($removePhoto) {
            $this->deleteStoredFile($profile->getPhotoKey());
            $profile->setPhotoKey(null);
        }

        $this->entityManager->persist($profile);
        $this->entityManager->flush();
    }

    public function photoExists(?string $photoKey): bool
    {
        return $this->getPhotoPath($photoKey) !== null;
    }

    public function getPhotoPath(?string $photoKey): ?string
    {
        if ($photoKey === null || $photoKey === '') {
            return null;
        }

        $safeKey = basename($photoKey);
        if ($safeKey !== $photoKey) {
            return null;
        }

        $path = $this->photoDirectory.DIRECTORY_SEPARATOR.$safeKey;

        return $this->filesystem->exists($path) && is_file($path) ? $path : null;
    }

    public function guessPhotoMimeType(string $path): string
    {
        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);

        if (is_string($mimeType) && isset(self::ALLOWED_PHOTO_MIME_EXTENSIONS[$mimeType])) {
            return $mimeType;
        }

        return 'application/octet-stream';
    }

    private function storePhoto(UploadedFile $file, ?string $previousKey): string
    {
        $violations = $this->validator->validate($file, [
            new Assert\Image(
                maxSize: '2M',
                mimeTypes: array_keys(self::ALLOWED_PHOTO_MIME_EXTENSIONS),
                maxSizeMessage: 'The profile photo is too large ({{ size }} {{ suffix }}). Maximum allowed size is 2 MB.',
                mimeTypesMessage: 'Please upload a valid JPG, PNG, or WebP image.',
            ),
        ]);

        if (count($violations) > 0) {
            throw new \InvalidArgumentException((string) $violations->get(0)->getMessage());
        }

        // UploadedFile::getMimeType() inspects the file contents via Symfony Mime/Fileinfo, not the client header.
        $realMimeType = (string) $file->getMimeType();
        $extension = self::ALLOWED_PHOTO_MIME_EXTENSIONS[$realMimeType] ?? null;
        if ($extension === null) {
            throw new \InvalidArgumentException('Please upload a valid JPG, PNG, or WebP image.');
        }

        $this->filesystem->mkdir($this->photoDirectory);

        $storageKey = bin2hex(random_bytes(16)).'.'.$extension;
        $file->move($this->photoDirectory, $storageKey);

        $this->deleteStoredFile($previousKey);

        return $storageKey;
    }

    private function deleteStoredFile(?string $photoKey): void
    {
        $existingPath = $this->getPhotoPath($photoKey);
        if ($existingPath !== null) {
            $this->filesystem->remove($existingPath);
        }
    }
}
