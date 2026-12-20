<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CourseResource;
use App\Security\Voter\CourseResourceVoter;
use App\Service\CourseResourceStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class CourseResourceController extends AbstractController
{
    private const int STREAM_CHUNK_BYTES = 8192;

    public function __construct(
        private readonly CourseResourceStorage $storage,
    ) {}

    #[IsGranted(CourseResourceVoter::VIEW, subject: 'resource')]
    #[Route('/courses/resources/{id}', name: 'app_course_resource_stream', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function serve(CourseResource $resource, Request $request): Response
    {
        if (!$resource->isReady()) {
            throw $this->createNotFoundException('This lesson resource is not available.');
        }

        try {
            $path = $this->storage->resolvePath($resource);
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException('This lesson resource could not be located.');
        }

        if (!is_file($path) || !is_readable($path)) {
            throw $this->createNotFoundException('This lesson resource file was not found.');
        }

        $fileSize = filesize($path);
        if (!is_int($fileSize) || $fileSize <= 0) {
            throw $this->createNotFoundException('This lesson resource file is empty.');
        }

        $start = 0;
        $end = $fileSize - 1;
        $isPartial = false;

        $rangeHeader = $request->headers->get('Range');
        if ($rangeHeader !== null && trim($rangeHeader) !== '') {
            $parsedRange = $this->parseByteRange($rangeHeader, $fileSize);
            if ($parsedRange === false) {
                return new Response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, [
                    'Accept-Ranges' => 'bytes',
                    'Content-Range' => sprintf('bytes */%d', $fileSize),
                ]);
            }

            if ($parsedRange !== null) {
                [$start, $end] = $parsedRange;
                $isPartial = true;
            }
        }

        $length = ($end - $start) + 1;
        $statusCode = $isPartial ? Response::HTTP_PARTIAL_CONTENT : Response::HTTP_OK;

        $response = new StreamedResponse(function () use ($path, $start, $length): void {
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                return;
            }

            try {
                if ($start > 0) {
                    fseek($handle, $start);
                }

                $remaining = $length;
                while ($remaining > 0 && !feof($handle)) {
                    $readSize = min(self::STREAM_CHUNK_BYTES, $remaining);
                    $buffer = fread($handle, $readSize);
                    if ($buffer === false || $buffer === '') {
                        break;
                    }

                    echo $buffer;
                    $remaining -= strlen($buffer);

                    if (connection_aborted() !== 0) {
                        break;
                    }
                }
            } finally {
                fclose($handle);
            }
        }, $statusCode);

        $dispositionType = $request->query->getBoolean('download')
            ? ResponseHeaderBag::DISPOSITION_ATTACHMENT
            : ResponseHeaderBag::DISPOSITION_INLINE;

        $fallbackAsciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $resource->getOriginalFilename());
        $disposition = $response->headers->makeDisposition(
            $dispositionType,
            $resource->getOriginalFilename(),
            $fallbackAsciiName !== null && $fallbackAsciiName !== '' ? $fallbackAsciiName : 'lesson-resource'
        );

        $response->headers->set('Content-Type', $resource->getMimeType());
        $response->headers->set('Content-Length', (string) $length);
        $response->headers->set('Accept-Ranges', 'bytes');
        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        if ($isPartial) {
            $response->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $fileSize));
        }

        return $response;
    }

    /**
     * Parses a single HTTP byte range (RFC 9110).
     *
     * Returns:
     * - array{int, int} for a valid range
     * - null if the header is not a single byte-range specifier we handle partially (serve full 200)
     * - false if the range is unsatisfiable (416)
     */
    private function parseByteRange(string $header, int $fileSize): array|false|null
    {
        if (!str_starts_with($header, 'bytes=')) {
            return null;
        }

        $spec = trim(substr($header, 6));
        if ($spec === '' || str_contains($spec, ',')) {
            return null;
        }

        if (!preg_match('/^(\d*)-(\d*)$/', $spec, $matches)) {
            return false;
        }

        $rawStart = $matches[1];
        $rawEnd = $matches[2];

        if ($rawStart === '' && $rawEnd === '') {
            return false;
        }

        if ($rawStart === '') {
            $suffixLength = (int) $rawEnd;
            if ($suffixLength <= 0) {
                return false;
            }

            $start = max(0, $fileSize - $suffixLength);
            $end = $fileSize - 1;

            return [$start, $end];
        }

        $start = (int) $rawStart;
        if ($start >= $fileSize) {
            return false;
        }

        $end = $rawEnd !== '' ? min((int) $rawEnd, $fileSize - 1) : $fileSize - 1;
        if ($end < $start) {
            return false;
        }

        return [$start, $end];
    }
}
