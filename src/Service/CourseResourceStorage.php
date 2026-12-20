<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CourseResource;
use App\Entity\Lesson;
use App\Enum\ResourceKind;
use App\Enum\ResourceStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CourseResourceStorage
{
    public const int MAX_VIDEO_BYTES = 200 * 1024 * 1024;
    public const int MAX_DOCUMENT_BYTES = 20 * 1024 * 1024;

    /**
     * @var array<string, array{kind: ResourceKind, ext: string, maxBytes: int}>
     */
    private const array ALLOWED_MIME_MAP = [
        'video/mp4' => ['kind' => ResourceKind::VIDEO, 'ext' => 'mp4', 'maxBytes' => self::MAX_VIDEO_BYTES],
        'video/webm' => ['kind' => ResourceKind::VIDEO, 'ext' => 'webm', 'maxBytes' => self::MAX_VIDEO_BYTES],
        'video/ogg' => ['kind' => ResourceKind::VIDEO, 'ext' => 'ogv', 'maxBytes' => self::MAX_VIDEO_BYTES],
        'video/quicktime' => ['kind' => ResourceKind::VIDEO, 'ext' => 'mov', 'maxBytes' => self::MAX_VIDEO_BYTES],
        'application/pdf' => ['kind' => ResourceKind::PDF, 'ext' => 'pdf', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/msword' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'doc', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'docx', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.ms-powerpoint' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'ppt', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'pptx', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.ms-excel' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'xls', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'xlsx', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.oasis.opendocument.text' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'odt', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/vnd.oasis.opendocument.presentation' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'odp', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'text/plain' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'txt', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'text/csv' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'csv', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'application/rtf' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'rtf', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
        'text/rtf' => ['kind' => ResourceKind::DOCUMENT, 'ext' => 'rtf', 'maxBytes' => self::MAX_DOCUMENT_BYTES],
    ];

    public function __construct(
        #[Autowire('%kernel.project_dir%/storage/lesson_resources')]
        private readonly string $storageDir,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function attachUploadedFile(
        Lesson $lesson,
        UploadedFile $file,
        bool $replaceExisting = true,
    ): CourseResource {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException($file->getErrorMessage() ?: 'The uploaded file is not valid.');
        }

        $mimeType = $this->detectRealMimeType($file);
        $spec = self::ALLOWED_MIME_MAP[$mimeType] ?? null;
        if ($spec === null) {
            throw new \InvalidArgumentException(sprintf(
                'Unsupported file type (%s). Allowed formats: MP4, WebM, OGG, MOV videos (max 200 MB), or PDF, DOC/DOCX, PPT/PPTX, XLS/XLSX, ODT, TXT, CSV, RTF documents (max 20 MB).',
                $mimeType !== '' ? $mimeType : 'unknown'
            ));
        }

        $sizeBytes = $file->getSize();
        if (!is_int($sizeBytes) || $sizeBytes <= 0) {
            throw new \InvalidArgumentException('The uploaded file appears to be empty.');
        }

        if ($sizeBytes > $spec['maxBytes']) {
            $limitMb = (int) ($spec['maxBytes'] / (1024 * 1024));
            throw new \InvalidArgumentException(sprintf(
                'File exceeds the %d MB maximum allowed size for %s files.',
                $limitMb,
                strtolower($spec['kind']->label())
            ));
        }

        $this->ensureStorageDirectoryExists();

        $storageKey = bin2hex(random_bytes(16)).'.'.$spec['ext'];
        $originalName = $this->sanitizeOriginalFilename($file->getClientOriginalName(), $spec['ext']);

        $resource = (new CourseResource())
            ->setLesson($lesson)
            ->setKind($spec['kind'])
            ->setOriginalFilename($originalName)
            ->setStorageKey($storageKey)
            ->setMimeType($mimeType)
            ->setSizeBytes($sizeBytes)
            ->setStatus(ResourceStatus::UPLOADING);

        try {
            $file->move($this->storageDir, $storageKey);
        } catch (FileException $exception) {
            $resource->setStatus(ResourceStatus::FAILED);
            throw new \RuntimeException('Failed to save uploaded lesson file.', 0, $exception);
        }

        $resource->setStatus(ResourceStatus::READY);

        if ($replaceExisting) {
            $this->removeAllForLesson($lesson);
        }

        $lesson->addResource($resource);
        $this->entityManager->persist($resource);
        $this->entityManager->flush();

        return $resource;
    }

    public function removeResource(CourseResource $resource, bool $flush = true): void
    {
        $this->deleteStoredFile($resource->getStorageKey());

        $lesson = $resource->getLesson();
        if ($lesson !== null) {
            $lesson->removeResource($resource);
        }

        $this->entityManager->remove($resource);

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function removeAllForLesson(Lesson $lesson, bool $flush = false): void
    {
        foreach ($lesson->getResources()->toArray() as $existing) {
            $this->deleteStoredFile($existing->getStorageKey());
            $lesson->removeResource($existing);
            $this->entityManager->remove($existing);
        }

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function resolvePath(CourseResource $resource): string
    {
        $storageKey = $resource->getStorageKey();
        if ($storageKey === '' || basename($storageKey) !== $storageKey || str_contains($storageKey, '..')) {
            throw new \InvalidArgumentException('Invalid resource storage key.');
        }

        return $this->storageDir.DIRECTORY_SEPARATOR.$storageKey;
    }

    /**
     * Generates a lightweight valid PDF file in storage/ for demo fixtures.
     */
    public function createSamplePdfResource(Lesson $lesson, string $courseTitle): CourseResource
    {
        $this->ensureStorageDirectoryExists();

        $storageKey = bin2hex(random_bytes(16)).'.pdf';
        $pdfBytes = $this->buildMinimalPdf($courseTitle, (string) $lesson->getTitle());
        $targetPath = $this->storageDir.DIRECTORY_SEPARATOR.$storageKey;

        if (@file_put_contents($targetPath, $pdfBytes) === false) {
            throw new \RuntimeException(sprintf('Could not write demo PDF resource to "%s".', $targetPath));
        }

        $slugTitle = preg_replace('/[^a-z0-9]+/i', '-', strtolower((string) $lesson->getTitle()));
        $slugTitle = trim((string) $slugTitle, '-') ?: 'lesson-handout';

        $resource = (new CourseResource())
            ->setLesson($lesson)
            ->setKind(ResourceKind::PDF)
            ->setOriginalFilename($slugTitle.'.pdf')
            ->setStorageKey($storageKey)
            ->setMimeType('application/pdf')
            ->setSizeBytes(strlen($pdfBytes))
            ->setStatus(ResourceStatus::READY);

        $lesson->addResource($resource);

        return $resource;
    }

    private function detectRealMimeType(UploadedFile $file): string
    {
        $pathname = $file->getPathname();
        $mimeType = $file->getMimeType();

        if ((!is_string($mimeType) || $mimeType === '' || $mimeType === 'application/octet-stream') && is_file($pathname)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->file($pathname);
            if (is_string($detected) && $detected !== '') {
                $mimeType = $detected;
            }
        }

        return strtolower(trim((string) $mimeType));
    }

    private function sanitizeOriginalFilename(string $rawName, string $fallbackExtension): string
    {
        $base = basename(str_replace('\\', '/', $rawName));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $base);
        $cleaned = trim((string) $cleaned);

        if ($cleaned === '' || $cleaned === '.' || $cleaned === '..') {
            return 'lesson-resource.'.$fallbackExtension;
        }

        if (mb_strlen($cleaned) > 240) {
            $ext = pathinfo($cleaned, PATHINFO_EXTENSION);
            $stem = mb_substr(pathinfo($cleaned, PATHINFO_FILENAME), 0, 220);

            return $ext !== '' ? $stem.'.'.$ext : $stem;
        }

        return $cleaned;
    }

    private function ensureStorageDirectoryExists(): void
    {
        if (is_dir($this->storageDir)) {
            return;
        }

        if (!@mkdir($this->storageDir, 0750, true) && !is_dir($this->storageDir)) {
            throw new \RuntimeException(sprintf('Unable to create storage directory "%s".', $this->storageDir));
        }
    }

    private function deleteStoredFile(string $storageKey): void
    {
        if ($storageKey === '' || basename($storageKey) !== $storageKey || str_contains($storageKey, '..')) {
            return;
        }

        $path = $this->storageDir.DIRECTORY_SEPARATOR.$storageKey;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function buildMinimalPdf(string $courseTitle, string $lessonTitle): string
    {
        $escape = static fn (string $text): string => str_replace(
            ['\\', '(', ')'],
            ['\\\\', '\\(', '\\)'],
            preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? $text
        );

        $line1 = $escape('MAAK Educational Marketplace - Lesson Handout');
        $line2 = $escape('Course: '.$courseTitle);
        $line3 = $escape('Lesson: '.$lessonTitle);
        $streamContent = sprintf(
            "BT\n/F1 16 Tf\n54 740 Td\n(%s) Tj\n0 -28 Td\n/F1 12 Tf\n(%s) Tj\n0 -20 Td\n(%s) Tj\nET\n",
            $line1,
            $line2,
            $line3
        );

        $objects = [
            1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            2 => "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            3 => "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n",
            4 => sprintf("4 0 obj\n<< /Length %d >>\nstream\n%sendstream\nendobj\n", strlen($streamContent), $streamContent),
            5 => "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $body) {
            $offsets[$index] = strlen($pdf);
            $pdf .= $body;
        }

        $xrefOffset = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", count($objects) + 1);
        foreach ($objects as $index => $_body) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$index]);
        }

        $pdf .= sprintf(
            "trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n",
            count($objects) + 1,
            $xrefOffset
        );

        return $pdf;
    }
}
