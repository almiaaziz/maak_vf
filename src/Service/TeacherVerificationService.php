<?php

namespace App\Service;

use App\Entity\TeacherProfile;
use App\Enum\VerificationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class TeacherVerificationService
{
    private const ALLOWED_MIME_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
        private Filesystem $filesystem,
        private TeacherStatsProvider $statsProvider,
        #[Autowire('%kernel.project_dir%/storage/teacher_verification')]
        private string $storageDirectory,
    ) {}

    public function canSubmit(TeacherProfile $profile): bool
    {
        $status = $this->statsProvider->getTeacherVerificationStatus($profile);

        return !in_array($status, [
            VerificationStatus::PENDING->value,
            VerificationStatus::VERIFIED->value,
        ], true);
    }

    public function submitProof(TeacherProfile $profile, UploadedFile $file): string
    {
        if (!$this->canSubmit($profile)) {
            throw new \LogicException('Verification proof cannot be uploaded when status is PENDING or VERIFIED.');
        }

        $violations = $this->validator->validate($file, [
            new Assert\File(
                maxSize: '5M',
                mimeTypes: array_keys(self::ALLOWED_MIME_EXTENSIONS),
                maxSizeMessage: 'The file is too large ({{ size }} {{ suffix }}). Maximum allowed size is 5 MB.',
                mimeTypesMessage: 'Only PDF, JPG, or PNG files are accepted.',
            ),
        ]);

        if (count($violations) > 0) {
            throw new \InvalidArgumentException((string) $violations->get(0)->getMessage());
        }

        $mimeType = (string) $file->getMimeType();
        $extension = self::ALLOWED_MIME_EXTENSIONS[$mimeType] ?? null;
        if ($extension === null) {
            throw new \InvalidArgumentException('Only PDF, JPG, or PNG files are accepted.');
        }

        $this->filesystem->mkdir($this->storageDirectory);

        $previousKey = $profile->getVerificationProofKey();
        $storageKey = bin2hex(random_bytes(16)).'.'.$extension;
        $file->move($this->storageDirectory, $storageKey);

        if ($previousKey !== null && $previousKey !== '') {
            $previousPath = $this->storageDirectory.DIRECTORY_SEPARATOR.basename($previousKey);
            if ($this->filesystem->exists($previousPath)) {
                $this->filesystem->remove($previousPath);
            }
        }

        $profile->setVerificationProofKey($storageKey);
        $profile->setVerificationStatus(VerificationStatus::PENDING->value);
        $profile->setRejectionReason(null);
        $profile->setVerifiedAt(null);
        $profile->setVerifiedBy(null);

        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        return $storageKey;
    }
}
