<?php

namespace App\Controller;

use App\Service\CatalogueProvider;
use App\Service\MarketplaceCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class MarketplaceController extends AbstractController
{
    #[Route('/courses', name: 'app_courses', methods: ['GET'])]
    public function courses(
        Request $request,
        CatalogueProvider $catalogueProvider,
    ): Response {
        $subject = $request->query->get('subject');
        $level = $request->query->get('level');
        $language = $request->query->get('language');
        $query = trim((string) $request->query->get('q'));
        $price = $request->query->get('price');
        $sort = (string) $request->query->get('sort', 'popular');
        if (!in_array($sort, ['popular', 'rating', 'price_asc'], true)) {
            $sort = 'popular';
        }

        // Only PUBLISHED courses of VERIFIED teachers from PostgreSQL appear here.
        $catalogue = $catalogueProvider->getCatalogue(
            query: $query !== '' ? $query : null,
            subject: is_string($subject) && $subject !== '' ? $subject : null,
            level: is_string($level) && $level !== '' ? $level : null,
            language: is_string($language) && $language !== '' ? $language : null,
            priceFilter: is_string($price) && $price !== '' ? $price : null,
            sort: $sort,
        );

        return $this->render('catalogue/index.html.twig', [
            'courses' => $catalogue['courses'],
            'subjects' => $catalogue['subjects'],
            'levels' => $catalogue['levels'],
            'languages' => $catalogue['languages'],
            'selectedSubject' => $subject,
            'selectedLevel' => $level,
            'selectedLanguage' => $language,
            'selectedPrice' => $price,
            'selectedSort' => $sort,
            'searchQuery' => $query,
        ]);
    }

    #[Route('/courses/{id}', name: 'app_course_show', methods: ['GET'])]
    public function course(string $id, CatalogueProvider $catalogueProvider): Response
    {
        if (!ctype_digit($id)) {
            throw $this->createNotFoundException('Course not found.');
        }

        $detail = $catalogueProvider->getCourseDetail((int) $id);
        if ($detail === null) {
            throw $this->createNotFoundException('Course not found.');
        }

        return $this->render('catalogue/show.html.twig', [
            'course' => $detail['course'],
            'teacher' => $detail['teacher'],
            'courseReviews' => $detail['courseReviews'],
        ]);
    }

    #[Route('/courses/{id}/review', name: 'app_course_review', methods: ['GET', 'POST'])]
    public function review(string $id, Request $request, MarketplaceCatalog $catalog): Response
    {
        $course = $this->findCourse($id, $catalog);
        $errors = [];
        $formData = [
            'rating' => 0,
            'comment' => '',
        ];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('course_review_'.$id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $rating = $request->request->getInt('rating', 0);
            $comment = trim($request->request->getString('comment'));
            $formData = [
                'rating' => $rating,
                'comment' => $comment,
            ];

            if ($rating < 1 || $rating > 5) {
                $errors['rating'] = 'Please select a rating between 1 and 5 stars.';
            }

            if (mb_strlen($comment) > 1000) {
                $errors['comment'] = 'Your review comment must be 1000 characters or fewer.';
            }

            if ($errors === []) {
                $this->addFlash('success', 'Thank you! Your review has been submitted.');

                return $this->redirectToRoute('app_course_show', ['id' => $course['id']]);
            }
        }

        return $this->render('catalogue/review.html.twig', [
            'course' => $course,
            'formData' => $formData,
            'errors' => $errors,
        ]);
    }

    #[Route('/teachers/{id}', name: 'app_teacher_public', methods: ['GET'])]
    public function teacher(string $id, CatalogueProvider $catalogueProvider): Response
    {
        if (!ctype_digit($id)) {
            throw $this->createNotFoundException('Teacher not found.');
        }

        $teacher = $catalogueProvider->getTeacherProfile((int) $id);
        if ($teacher === null) {
            throw $this->createNotFoundException('Teacher not found.');
        }

        return $this->render('teachers/show.html.twig', [
            'teacher' => $teacher,
            'courses' => $teacher['courses'],
        ]);
    }

    #[Route('/about', name: 'app_about', methods: ['GET'])]
    public function about(): Response
    {
        return $this->render('pages/about.html.twig');
    }

    #[Route('/checkout/{courseId}', name: 'app_checkout', methods: ['GET', 'POST'])]
    public function checkout(string $courseId, MarketplaceCatalog $catalog): Response
    {
        $course = $this->findCourse($courseId, $catalog);
        $purchase = $this->buildSamplePurchase($course, 'PENDING');

        return $this->render('pages/checkout.html.twig', [
            'course' => $course,
            'purchase' => $purchase,
        ]);
    }

    #[Route('/payment/{courseId}', name: 'app_payment_status', methods: ['GET', 'POST'])]
    public function payment(string $courseId, Request $request, MarketplaceCatalog $catalog): Response
    {
        if ($request->isMethod('POST') && !$this->isCsrfTokenValid('checkout', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid checkout token.');
        }

        $course = $this->findCourse($courseId, $catalog);
        $status = strtoupper((string) $request->query->get('status', 'PENDING'));
        if (!in_array($status, ['PENDING', 'PAID', 'FAILED', 'CANCELLED'], true)) {
            $status = 'PENDING';
        }

        return $this->render('pages/payment.html.twig', [
            'course' => $course,
            'courseId' => $courseId,
            'purchase' => $this->buildSamplePurchase($course, $status),
        ]);
    }

    #[Route('/payment/{courseId}/success', name: 'app_payment_success', methods: ['GET'])]
    public function paymentSuccess(string $courseId, MarketplaceCatalog $catalog): Response
    {
        $course = $this->findCourse($courseId, $catalog);

        return $this->render('pages/payment_success.html.twig', [
            'course' => $course,
            'purchase' => $this->buildSamplePurchase($course, 'PAID'),
        ]);
    }

    #[Route('/payment/{courseId}/failed', name: 'app_payment_failed', methods: ['GET'])]
    public function paymentFailed(string $courseId, Request $request, MarketplaceCatalog $catalog): Response
    {
        $course = $this->findCourse($courseId, $catalog);
        $status = strtoupper((string) $request->query->get('status', 'FAILED'));
        if (!in_array($status, ['FAILED', 'CANCELLED'], true)) {
            $status = 'FAILED';
        }

        return $this->render('pages/payment_failed.html.twig', [
            'course' => $course,
            'purchase' => $this->buildSamplePurchase($course, $status),
        ]);
    }

    #[Route('/learn', name: 'app_who_is_learning', methods: ['GET'])]
    public function whoIsLearning(Request $request): Response
    {
        $courseId = $request->query->get('courseId');

        return $this->render('pages/who_is_learning.html.twig', [
            'children' => $this->sampleLearners(),
            'courseId' => is_string($courseId) && $courseId !== '' ? $courseId : null,
        ]);
    }

    #[Route('/learn/pin/{childId}', name: 'app_learn_pin', requirements: ['childId' => '[A-Za-z0-9_-]+'], methods: ['GET', 'POST'])]
    public function learnPin(string $childId, Request $request): Response
    {
        $child = $this->findSampleLearner($childId);
        $courseId = $request->query->get('courseId');
        $targetCourseId = is_string($courseId) && $courseId !== '' ? $courseId : 'algebra-essentials';
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('learn_pin_'.$childId, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            $pin = $request->request->getString('pin');
            if (!preg_match('/^\d{4}$/', $pin)) {
                $error = 'Please enter a valid 4-digit numeric PIN.';
            } else {
                $this->addFlash('success', sprintf('Welcome back, %s!', $child['firstName']));

                return $this->redirectToRoute('app_learn', [
                    'courseId' => $targetCourseId,
                    'learner' => $child['id'],
                ]);
            }
        }

        return $this->render('pages/learn_pin.html.twig', [
            'child' => $child,
            'courseId' => is_string($courseId) && $courseId !== '' ? $courseId : null,
            'error' => $error,
        ]);
    }

    #[Route('/learn/{courseId}/complete', name: 'app_learn_complete', methods: ['POST'])]
    public function learnComplete(string $courseId, Request $request, MarketplaceCatalog $catalog): Response
    {
        $course = $this->findCourse($courseId, $catalog);

        if (!$this->isCsrfTokenValid('learn_complete_'.$courseId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $lessonId = $request->request->getString('lesson', '1');
        if ($request->hasSession()) {
            $session = $request->getSession();
            $sessionKey = 'learn_completed_'.$courseId;
            /** @var list<string> $completedIds */
            $completedIds = $session->get($sessionKey, ['1', '2', '3']);
            if (!in_array($lessonId, $completedIds, true)) {
                $completedIds[] = $lessonId;
            }
            $session->set($sessionKey, $completedIds);
        }

        $this->addFlash('success', 'Lesson marked as complete.');

        return $this->redirectToRoute('app_learn', [
            'courseId' => $course['id'],
            'lesson' => $lessonId,
        ]);
    }

    #[Route('/learn/{courseId}', name: 'app_learn', methods: ['GET'])]
    public function learn(string $courseId, Request $request, MarketplaceCatalog $catalog): Response
    {
        $course = $this->findCourse($courseId, $catalog);

        $completedIds = ['1', '2', '3'];
        if ($request->hasSession()) {
            $completedIds = $request->getSession()->get('learn_completed_'.$courseId, $completedIds);
        }

        $sections = [];
        $flatLessons = [];
        $counter = 1;
        foreach ($course['sections'] as $section) {
            $sectionLessons = [];
            foreach ($section['lessons'] as $lesson) {
                $lessonId = (string) $counter;
                $enriched = [
                    ...$lesson,
                    'id' => $lessonId,
                    'completed' => in_array($lessonId, $completedIds, true),
                ];
                $sectionLessons[] = $enriched;
                $flatLessons[] = $enriched;
                ++$counter;
            }
            $sections[] = [
                'title' => $section['title'],
                'lessons' => $sectionLessons,
            ];
        }

        $requestedLessonId = (string) $request->query->get('lesson', '1');
        $currentIndex = 0;
        foreach ($flatLessons as $index => $lesson) {
            if ($lesson['id'] === $requestedLessonId) {
                $currentIndex = $index;
                break;
            }
        }

        $currentLesson = $flatLessons[$currentIndex];
        $prevLesson = $currentIndex > 0 ? $flatLessons[$currentIndex - 1] : null;
        $nextLesson = $currentIndex < count($flatLessons) - 1 ? $flatLessons[$currentIndex + 1] : null;

        if ($request->query->getBoolean('download') && $currentLesson['type'] !== 'Video') {
            $filename = preg_replace('/[^a-z0-9-]+/', '-', strtolower($currentLesson['title'])).'.txt';

            return new Response(
                "MAAK Sample Lesson Resource\nCourse: {$course['title']}\nLesson: {$currentLesson['title']} ({$currentLesson['type']})\n",
                Response::HTTP_OK,
                [
                    'Content-Type' => 'text/plain; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                ]
            );
        }

        $totalCount = count($flatLessons);
        $completedCount = count(array_filter($flatLessons, static fn (array $lesson): bool => $lesson['completed']));
        $progressPercent = $totalCount > 0 ? (int) round(($completedCount / $totalCount) * 100) : 0;

        return $this->render('pages/learn.html.twig', [
            'course' => $course,
            'sections' => $sections,
            'currentLesson' => $currentLesson,
            'prevLesson' => $prevLesson,
            'nextLesson' => $nextLesson,
            'completedCount' => $completedCount,
            'totalCount' => $totalCount,
            'progressPercent' => $progressPercent,
        ]);
    }

    /** @return array<string, mixed> */
    private function findCourse(string $courseId, MarketplaceCatalog $catalog): array
    {
        foreach ($catalog->all() as $course) {
            if ($course['id'] === $courseId) {
                return $course;
            }
        }

        throw $this->createNotFoundException('Course not found.');
    }

    /**
     * Sample purchase/payment record using class-diagram field names until Doctrine persistence is wired.
     *
     * @param array<string, mixed> $course
     * @return array<string, mixed>
     */
    private function buildSamplePurchase(array $course, string $status): array
    {
        return [
            'reference' => 'ORD-'.strtoupper(substr(md5((string) $course['id']), 0, 6)),
            'courseId' => $course['id'],
            'courseTitle' => $course['title'],
            'amount' => $course['price'],
            'currency' => 'TND',
            'status' => $status,
            'createdAt' => '2026-12-15',
        ];
    }

    /**
     * Sample active child profiles for the "Who is learning?" picker.
     *
     * @return list<array<string, mixed>>
     */
    private function sampleLearners(): array
    {
        return [
            ['id' => 'youssef', 'firstName' => 'Youssef', 'schoolLevel' => 'Middle school (Grades 7-9)', 'birthYear' => 2013],
            ['id' => 'sara', 'firstName' => 'Sara', 'schoolLevel' => 'Primary (Grades 1-6)', 'birthYear' => 2017],
            ['id' => 'lina', 'firstName' => 'Lina', 'schoolLevel' => 'Middle school (Grades 7-9)', 'birthYear' => 2012],
        ];
    }

    /** @return array<string, mixed> */
    private function findSampleLearner(string $childId): array
    {
        foreach ($this->sampleLearners() as $learner) {
            if ($learner['id'] === $childId) {
                return $learner;
            }
        }

        throw $this->createNotFoundException('Learner profile not found.');
    }
}
