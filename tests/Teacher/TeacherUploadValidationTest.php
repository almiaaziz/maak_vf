<?php

namespace App\Tests\Teacher;

use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Service\TeacherProfileManager;
use App\Service\TeacherVerificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class TeacherUploadValidationTest extends KernelTestCase
{
    private const VALID_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private EntityManagerInterface $entityManager;
    private TeacherProfileManager $profileManager;
    private TeacherVerificationService $verificationService;
    private string $projectDir;

    /** @var list<User> */
    private array $createdUsers = [];

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<string> */
    private array $storedPhotos = [];

    /** @var list<string> */
    private array $storedProofs = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->profileManager = $container->get(TeacherProfileManager::class);
        $this->verificationService = $container->get(TeacherVerificationService::class);
        $this->projectDir = (string) $container->getParameter('kernel.project_dir');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach ($this->storedPhotos as $key) {
            $path = $this->projectDir.'/storage/teacher_photos/'.basename($key);
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach ($this->storedProofs as $key) {
            $path = $this->projectDir.'/storage/teacher_verification/'.basename($key);
            if (is_file($path)) {
                @unlink($path);
            }
        }

        if ($this->entityManager->isOpen()) {
            foreach ($this->createdUsers as $user) {
                $managed = $this->entityManager->find(User::class, $user->getId());
                if ($managed instanceof User) {
                    $this->entityManager->remove($managed);
                }
            }
            $this->entityManager->flush();
        }

        $this->tempFiles = [];
        $this->storedPhotos = [];
        $this->storedProofs = [];
        $this->createdUsers = [];
        parent::tearDown();
    }

    public function testPhotoUploadAndRemovalFlow(): void
    {
        $profile = $this->persistTeacherProfile(VerificationStatus::VERIFIED);

        $tmpPng = $this->createTempFile('avatar.png', (string) base64_decode(self::VALID_PNG_BASE64, true));
        $upload = new UploadedFile($tmpPng, 'avatar.png', 'image/png', null, true);

        $this->profileManager->save($profile, $upload, false);

        $photoKey = $profile->getPhotoKey();
        self::assertNotNull($photoKey);
        self::assertStringEndsWith('.png', $photoKey);
        self::assertNotSame('avatar.png', $photoKey);
        self::assertTrue($this->profileManager->photoExists($photoKey));
        $this->storedPhotos[] = $photoKey;

        // Removing the photo deletes the stored file and clears photoKey
        $this->profileManager->save($profile, null, true);
        self::assertNull($profile->getPhotoKey());
        self::assertFalse($this->profileManager->photoExists($photoKey));
    }

    public function testPhotoRejectsFakeMimeTypeAndOversizedFiles(): void
    {
        $profile = $this->persistTeacherProfile(VerificationStatus::VERIFIED);

        // Plain text pretending to be a .jpg must fail real MIME / image inspection
        $fakeJpg = $this->createTempFile('spoof.jpg', 'not-a-real-jpeg-file');
        $fakeUpload = new UploadedFile($fakeJpg, 'spoof.jpg', 'image/jpeg', null, true);

        try {
            $this->profileManager->save($profile, $fakeUpload, false);
            self::fail('Expected spoofed JPG file to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertNotEmpty($exception->getMessage());
        }
        self::assertNull($profile->getPhotoKey());

        // Oversized (> 2 MB) PNG must fail
        $pngHeader = (string) base64_decode(self::VALID_PNG_BASE64, true);
        $oversizedPng = $this->createTempFile('huge.png', $pngHeader.str_repeat('A', 2_200_000));
        $oversizedUpload = new UploadedFile($oversizedPng, 'huge.png', 'image/png', null, true);

        try {
            $this->profileManager->save($profile, $oversizedUpload, false);
            self::fail('Expected >2 MB image to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('2 MB', $exception->getMessage());
        }
        self::assertNull($profile->getPhotoKey());
    }

    public function testVerificationProofValidationAndStatusTransitions(): void
    {
        $profile = $this->persistTeacherProfile(VerificationStatus::NOT_SUBMITTED);

        // Reject invalid MIME type
        $badFile = $this->createTempFile('evil.pdf', "Plain text disguised as PDF\n");
        $badUpload = new UploadedFile($badFile, 'evil.pdf', 'application/pdf', null, true);

        try {
            $this->verificationService->submitProof($profile, $badUpload);
            self::fail('Expected invalid PDF MIME to throw InvalidArgumentException.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('PDF, JPG, or PNG', $exception->getMessage());
        }
        self::assertSame(VerificationStatus::NOT_SUBMITTED->value, $profile->getVerificationStatus());

        // Reject > 5 MB PDF
        $pdfBytes = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n%%EOF\n";
        $hugePdf = $this->createTempFile('huge.pdf', $pdfBytes.str_repeat('0', 5_300_000));
        $hugeUpload = new UploadedFile($hugePdf, 'huge.pdf', 'application/pdf', null, true);

        try {
            $this->verificationService->submitProof($profile, $hugeUpload);
            self::fail('Expected >5 MB proof to throw InvalidArgumentException.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('5 MB', $exception->getMessage());
        }

        // Valid PDF transitions NOT_SUBMITTED -> PENDING
        $validPdf = $this->createTempFile('student-card.pdf', $pdfBytes);
        $validUpload = new UploadedFile($validPdf, 'student-card.pdf', 'application/pdf', null, true);
        $key = $this->verificationService->submitProof($profile, $validUpload);
        $this->storedProofs[] = $key;

        self::assertStringEndsWith('.pdf', $key);
        self::assertSame(VerificationStatus::PENDING->value, $profile->getVerificationStatus());
        self::assertFalse($this->verificationService->canSubmit($profile));

        // Cannot re-upload while PENDING
        $secondPdf = $this->createTempFile('second.pdf', $pdfBytes);
        $secondUpload = new UploadedFile($secondPdf, 'second.pdf', 'application/pdf', null, true);
        $this->expectException(\LogicException::class);
        $this->verificationService->submitProof($profile, $secondUpload);
    }

    public function testRejectedTeacherCanResubmitProofAndClearsRejectionReason(): void
    {
        $profile = $this->persistTeacherProfile(VerificationStatus::REJECTED);
        $profile->setRejectionReason('Image was too blurry.');
        $this->entityManager->flush();

        self::assertTrue($this->verificationService->canSubmit($profile));

        $validPng = $this->createTempFile('clear-id.png', (string) base64_decode(self::VALID_PNG_BASE64, true));
        $upload = new UploadedFile($validPng, 'clear-id.png', 'image/png', null, true);
        $key = $this->verificationService->submitProof($profile, $upload);
        $this->storedProofs[] = $key;

        self::assertSame(VerificationStatus::PENDING->value, $profile->getVerificationStatus());
        self::assertNull($profile->getRejectionReason());
    }

    private function createTempFile(string $filename, string $contents): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'maak_test_'.bin2hex(random_bytes(5)).'_'.$filename;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function persistTeacherProfile(VerificationStatus $status): TeacherProfile
    {
        $now = new \DateTimeImmutable();
        $user = (new User())
            ->setEmail('upload_test_'.bin2hex(random_bytes(5)).'@maak.test')
            ->setPassword('hashed_test_'.bin2hex(random_bytes(8)))
            ->setRoles([UserRole::ROLE_TEACHER->value])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $profile = (new TeacherProfile())
            ->setUser($user)
            ->setFirstName('Upload')
            ->setLastName('Tester')
            ->setUniversity('University of Tunis')
            ->setFieldOfStudy('Computer Science')
            ->setAcademicDegree('Bachelor')
            ->setPhone('+216 20 999 000')
            ->setVerificationStatus($status->value);

        $this->entityManager->persist($user);
        $this->entityManager->persist($profile);
        $this->entityManager->flush();

        $this->createdUsers[] = $user;

        return $profile;
    }
}
