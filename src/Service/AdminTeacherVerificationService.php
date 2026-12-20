<?php

namespace App\Service;

use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\VerificationStatus;
use App\Repository\TeacherProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Handles admin review of teacher verification submissions and private proof retrieval.
 */
final readonly class AdminTeacherVerificationService
{
    private const ALLOWED_MIME_TYPES = [
        'application/pdf' => 'PDF',
        'image/jpeg' => 'IMAGE',
        'image/png' => 'IMAGE',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeacherProfileRepository $teacherProfiles,
        private TeacherStatsProvider $statsProvider,
        private Filesystem $filesystem,
        private AuditLogger $auditLogger,
        #[Autowire('%kernel.project_dir%/storage/teacher_verification')]
        private string $storageDirectory,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listPending(): array
    {
        $profiles = $this->teacherProfiles->findByVerificationStatus(VerificationStatus::PENDING);

        return array_map(
            fn (TeacherProfile $profile): array => $this->buildViewModel($profile),
            $profiles,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function buildViewModel(TeacherProfile $profile): array
    {
        $user = $profile->getUser();
        $proofInfo = $this->getProofFileInfo($profile);
        $proofKey = $profile->getVerificationProofKey();
        $proofKind = $proofInfo !== null
            ? ($proofInfo['isPdf'] ? 'PDF' : 'IMAGE')
            : $this->inferKindFromKey($proofKey);

        $submittedAt = null;
        if ($proofInfo !== null) {
            $mtime = @filemtime($proofInfo['path']);
            if ($mtime !== false) {
                $submittedAt = (new \DateTimeImmutable())->setTimestamp($mtime);
            }
        }
        $submittedAt ??= $user?->getUpdatedAt() ?? $user?->getCreatedAt();

        return [
            'id' => $profile->getId(),
            'firstName' => $profile->getFirstName() ?? '',
            'lastName' => $profile->getLastName() ?? '',
            'fullName' => $this->statsProvider->getTeacherName($profile),
            'email' => $user?->getEmail() ?? '',
            'phone' => $profile->getPhone() ?? '',
            'university' => $profile->getUniversity() ?? '',
            'fieldOfStudy' => $profile->getFieldOfStudy() ?? '',
            'studyYear' => $profile->getStudyYear(),
            'academicDegree' => $profile->getAcademicDegree() ?? '',
            'bio' => $profile->getBio(),
            'verificationStatus' => $this->statsProvider->getTeacherVerificationStatus($profile),
            'verifiedAt' => $profile->getVerifiedAt(),
            'verifiedBy' => $profile->getVerifiedBy(),
            'rejectionReason' => $profile->getRejectionReason(),
            'proofFilename' => $proofInfo['filename'] ?? ($proofKey ? basename($proofKey) : null),
            'proofKind' => $proofKind,
            'proofExists' => $proofInfo !== null,
            'submittedAt' => $submittedAt,
        ];
    }

    /**
     * @return ?array{path: string, mimeType: string, filename: string, isPdf: bool}
     */
    public function getProofFileInfo(TeacherProfile $profile): ?array
    {
        $proofKey = $profile->getVerificationProofKey();
        if ($proofKey === null || $proofKey === '') {
            return null;
        }

        $safeKey = basename($proofKey);
        if ($safeKey !== $proofKey) {
            return null;
        }

        $path = $this->storageDirectory.DIRECTORY_SEPARATOR.$safeKey;
        if (!$this->filesystem->exists($path) || !is_file($path)) {
            return null;
        }

        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);
        if (!is_string($mimeType) || !isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
            return null;
        }

        return [
            'path' => $path,
            'mimeType' => $mimeType,
            'filename' => $safeKey,
            'isPdf' => $mimeType === 'application/pdf',
        ];
    }

    public function approve(TeacherProfile $profile, User $admin): void
    {
        if ($admin->getId() === null) {
            throw new \LogicException('Administrator account must be persisted before reviewing verifications.');
        }

        $currentStatus = $this->statsProvider->getTeacherVerificationStatus($profile);
        if ($currentStatus !== VerificationStatus::PENDING->value) {
            throw new \DomainException('Only pending verification requests can be approved.');
        }

        $profile
            ->setVerificationStatus(VerificationStatus::VERIFIED->value)
            ->setVerifiedBy($admin->getId())
            ->setVerifiedAt(new \DateTimeImmutable())
            ->setRejectionReason(null);

        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'TEACHER_VERIFIED',
            entityType: 'TeacherProfile',
            entityId: $profile->getId(),
            before: ['verificationStatus' => $currentStatus],
            after: [
                'verificationStatus' => VerificationStatus::VERIFIED->value,
                'verifiedBy' => $admin->getId(),
            ],
            actor: $admin,
        );
    }

    public function reject(TeacherProfile $profile, User $admin, string $reason): void
    {
        if ($admin->getId() === null) {
            throw new \LogicException('Administrator account must be persisted before reviewing verifications.');
        }

        $currentStatus = $this->statsProvider->getTeacherVerificationStatus($profile);
        if ($currentStatus !== VerificationStatus::PENDING->value) {
            throw new \DomainException('Only pending verification requests can be rejected.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new \InvalidArgumentException('A rejection reason is required.');
        }

        if (mb_strlen($trimmedReason) > 255) {
            throw new \InvalidArgumentException('Rejection reason must be 255 characters or fewer.');
        }

        $profile
            ->setVerificationStatus(VerificationStatus::REJECTED->value)
            ->setRejectionReason($trimmedReason)
            ->setVerifiedBy(null)
            ->setVerifiedAt(null);

        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'TEACHER_VERIFICATION_REJECTED',
            entityType: 'TeacherProfile',
            entityId: $profile->getId(),
            before: ['verificationStatus' => $currentStatus],
            after: [
                'verificationStatus' => VerificationStatus::REJECTED->value,
                'rejectionReason' => $trimmedReason,
            ],
            actor: $admin,
        );
    }

    private function inferKindFromKey(?string $proofKey): ?string
    {
        if ($proofKey === null || $proofKey === '') {
            return null;
        }

        $ext = strtolower(pathinfo($proofKey, \PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            return 'PDF';
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            return 'IMAGE';
        }

        return null;
    }
}
