<?php

namespace App\Controller;

use App\Entity\Course;
use App\Entity\CourseSection;
use App\Entity\Lesson;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\LessonKind;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Form\CourseType;
use App\Form\TeacherProfileType;
use App\Form\TeacherVerificationType;
use App\Repository\TeacherProfileRepository;
use App\Security\Voter\CourseVoter;
use App\Service\CourseManager;
use App\Service\CourseResourceStorage;
use App\Service\CurriculumManager;
use App\Service\TeacherProfileManager;
use App\Service\TeacherStatsProvider;
use App\Service\TeacherVerificationService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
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
        private readonly CourseManager $courseManager,
        private readonly CurriculumManager $curriculumManager,
        private readonly CourseResourceStorage $resourceStorage,
        private readonly TeacherStatsProvider $statsProvider,
    ) {}

    #[Route('/dashboard', name: 'dashboard', methods: ['GET'])]
    public function dashboard(): Response
    {
        $context = $this->teacherViewContext('dashboard', 'Dashboard');
        $profile = $context['profile'] instanceof TeacherProfile ? $context['profile'] : null;

        return $this->render('dashboard/teacher/index.html.twig', [
            ...$context,
            'dashboardSummary' => $this->courseManager->getDashboardSummary($profile),
        ]);
    }

    #[Route('/profile', name: 'profile', methods: ['GET', 'POST'])]
    public function profile(Request $request, TeacherProfileManager $profileManager): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $profileManager->getOrCreateForUser($user);
        $form = $this->createForm(TeacherProfileType::class, $profile);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var ?UploadedFile $photo */
            $photo = $form->get('photo')->getData();
            $removePhoto = (bool) $form->get('removePhoto')->getData();

            try {
                $profileManager->save($profile, $photo, $removePhoto);
                $this->addFlash('success', 'Your teacher profile has been updated.');

                return $this->redirectToRoute('app_teacher_profile');
            } catch (\InvalidArgumentException $exception) {
                $form->get('photo')->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->renderPage('profile', [
            'profileForm' => $form,
        ]);
    }

    #[Route('/verification', name: 'verification', methods: ['GET', 'POST'])]
    public function verification(
        Request $request,
        TeacherProfileManager $profileManager,
        TeacherVerificationService $verificationService,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $profileManager->getOrCreateForUser($user);
        $canUpload = $verificationService->canSubmit($profile);

        if ($request->isMethod('POST') && !$canUpload) {
            $status = $this->statsProvider->getTeacherVerificationStatus($profile);
            $this->addFlash('error', 'You cannot upload a new verification proof while your status is '.$status.'.');

            return $this->redirectToRoute('app_teacher_verification');
        }

        $form = $this->createForm(TeacherVerificationType::class);
        $form->handleRequest($request);

        if ($canUpload && $form->isSubmitted() && $form->isValid()) {
            $proofFile = $form->get('proof')->getData();
            if ($proofFile instanceof UploadedFile) {
                try {
                    $verificationService->submitProof($profile, $proofFile);
                    $this->addFlash('success', 'Your verification proof has been uploaded and is now pending review.');

                    return $this->redirectToRoute('app_teacher_verification');
                } catch (\InvalidArgumentException $exception) {
                    $form->get('proof')->addError(new FormError($exception->getMessage()));
                }
            }
        }

        return $this->renderPage('verification', [
            'profile' => $profile,
            'canUpload' => $canUpload,
            'verificationForm' => $form,
        ]);
    }

    #[IsGranted(CourseVoter::CREATE)]
    #[Route('/courses/new', name: 'course_new', methods: ['GET', 'POST'])]
    public function newCourse(Request $request, TeacherProfileManager $profileManager): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $profileManager->getOrCreateForUser($user);
        $course = new Course();
        $course->setLanguage('French');
        $course->setCurrency('TND');
        $course->setLearningObjectives(['']);

        $form = $this->createForm(CourseType::class, $course);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var ?UploadedFile $thumbnail */
            $thumbnail = $form->get('thumbnail')->getData();
            $this->courseManager->create($profile, $course, $thumbnail);

            $this->addFlash('success', sprintf('Course "%s" created as a draft.', $course->getTitle()));

            return $this->redirectToRoute('app_teacher_section', ['section' => 'courses']);
        }

        return $this->render('dashboard/course_new.html.twig', [
            ...$this->teacherViewContext('new-course', 'Create a course'),
            'courseForm' => $form,
            'course' => $course,
            'isEdit' => false,
        ]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/edit', name: 'course_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function editCourse(Course $course, Request $request): Response
    {
        if ($course->isDeleted()) {
            throw $this->createNotFoundException('Course not found.');
        }

        $form = $this->createForm(CourseType::class, $course);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var ?UploadedFile $thumbnail */
            $thumbnail = $form->get('thumbnail')->getData();
            $this->courseManager->update($course, $thumbnail);

            $this->addFlash('success', sprintf('Course "%s" updated.', $course->getTitle()));

            return $this->redirectToRoute('app_teacher_section', ['section' => 'courses']);
        }

        return $this->render('dashboard/course_new.html.twig', [
            ...$this->teacherViewContext('courses', 'Edit '.$course->getTitle()),
            'courseForm' => $form,
            'course' => $course,
            'isEdit' => true,
            'latestModerationReason' => $this->courseManager->getLastModerationReason($course),
            'moderationHistory' => $this->courseManager->getModerationHistory($course),
        ]);
    }

    #[IsGranted(CourseVoter::DELETE, subject: 'course')]
    #[Route('/courses/{id}/delete', name: 'course_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteCourse(Course $course, Request $request): Response
    {
        return $this->archiveCourse($course, $request);
    }

    #[IsGranted(CourseVoter::DELETE, subject: 'course')]
    #[Route('/courses/{id}/archive', name: 'course_archive', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function archiveCourse(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('course_archive_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->courseManager->archive($course);
        $this->addFlash('success', sprintf('Course "%s" has been archived.', $course->getTitle()));

        if ($request->request->getString('_redirect') === 'dashboard') {
            return $this->redirectToRoute('app_teacher_dashboard');
        }

        return $this->redirectToRoute('app_teacher_section', ['section' => 'courses']);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum', name: 'course_curriculum', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function courseCurriculum(Course $course): Response
    {
        if ($course->isDeleted()) {
            throw $this->createNotFoundException('Course not found.');
        }

        $moderationHistory = $this->courseManager->getModerationHistory($course);

        return $this->render('dashboard/teacher/curriculum.html.twig', [
            ...$this->teacherViewContext('courses', 'Curriculum — '.$course->getTitle()),
            'course' => $course,
            'sections' => $this->curriculumManager->getCurriculumTree($course),
            'totalDurationFormatted' => $this->curriculumManager->formatDuration($course->getTotalDurationSeconds()),
            'canSubmitForReview' => $this->courseManager->canSubmitForReview($course),
            'submissionBlockers' => $this->courseManager->getSubmissionBlockers($course),
            'changesRequestedReason' => $this->courseManager->getLastChangesRequestedReason($course),
            'latestModerationReason' => $this->courseManager->getLastModerationReason($course),
            'latestModerationEvent' => $moderationHistory[0] ?? null,
            'moderationHistory' => $moderationHistory,
        ]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/add', name: 'curriculum_section_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addCurriculumSection(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('curriculum_section_add_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $section = $this->curriculumManager->addSection($course, $request->request->getString('title'));
            $this->addFlash('success', sprintf('Section "%s" added.', $section->getTitle()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/rename', name: 'curriculum_section_rename', requirements: ['id' => '\d+', 'sectionId' => '\d+'], methods: ['POST'])]
    public function renameCurriculumSection(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_section_rename_'.$section->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->curriculumManager->renameSection($course, $section, $request->request->getString('title'));
            $this->addFlash('success', sprintf('Section renamed to "%s".', $section->getTitle()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/delete', name: 'curriculum_section_delete', requirements: ['id' => '\d+', 'sectionId' => '\d+'], methods: ['POST'])]
    public function deleteCurriculumSection(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_section_delete_'.$section->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->curriculumManager->deleteSection($course, $section);
        $this->addFlash('success', 'Section deleted.');

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/move', name: 'curriculum_section_move', requirements: ['id' => '\d+', 'sectionId' => '\d+'], methods: ['POST'])]
    public function moveCurriculumSection(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_section_move_'.$section->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->curriculumManager->moveSection($course, $section, $request->request->getString('direction', 'up'));
        $this->addFlash('success', 'Section order updated.');

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/lessons/add', name: 'curriculum_lesson_add', requirements: ['id' => '\d+', 'sectionId' => '\d+'], methods: ['POST'])]
    public function addCurriculumLesson(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_lesson_add_'.$section->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $kind = LessonKind::tryFrom(strtoupper($request->request->getString('kind', LessonKind::VIDEO->value))) ?? LessonKind::VIDEO;
            $durationSeconds = $this->curriculumManager->parseDurationSeconds($request->request->getString('duration'));
            $lesson = $this->curriculumManager->addLesson(
                $course,
                $section,
                $request->request->getString('title'),
                $request->request->getString('description'),
                $kind,
                $durationSeconds,
                $request->request->getBoolean('isFreePreview'),
            );
            $this->addFlash('success', sprintf('Lesson "%s" added.', $lesson->getTitle()));

            $uploadedFile = $request->files->get('resourceFile');
            if ($uploadedFile instanceof UploadedFile) {
                try {
                    $resource = $this->resourceStorage->attachUploadedFile($lesson, $uploadedFile, replaceExisting: true);
                    $this->addFlash('success', sprintf('Uploaded "%s" for lesson "%s".', $resource->getOriginalFilename(), $lesson->getTitle()));
                } catch (\InvalidArgumentException|\RuntimeException $uploadException) {
                    $this->addFlash('error', $uploadException->getMessage());
                }
            }
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/lessons/{lessonId}/edit', name: 'curriculum_lesson_edit', requirements: ['id' => '\d+', 'sectionId' => '\d+', 'lessonId' => '\d+'], methods: ['POST'])]
    public function editCurriculumLesson(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        #[MapEntity(id: 'lessonId')] Lesson $lesson,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_lesson_edit_'.$lesson->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $kind = LessonKind::tryFrom(strtoupper($request->request->getString('kind', LessonKind::VIDEO->value))) ?? LessonKind::VIDEO;
            $durationSeconds = $this->curriculumManager->parseDurationSeconds($request->request->getString('duration'));
            $this->curriculumManager->editLesson(
                $course,
                $section,
                $lesson,
                $request->request->getString('title'),
                $request->request->getString('description'),
                $kind,
                $durationSeconds,
                $request->request->getBoolean('isFreePreview'),
            );

            $uploadedFile = $request->files->get('resourceFile');
            if ($uploadedFile instanceof UploadedFile) {
                try {
                    $resource = $this->resourceStorage->attachUploadedFile($lesson, $uploadedFile, replaceExisting: true);
                    $this->addFlash('success', sprintf('Uploaded "%s" for lesson "%s".', $resource->getOriginalFilename(), $lesson->getTitle()));
                } catch (\InvalidArgumentException|\RuntimeException $uploadException) {
                    $this->addFlash('error', $uploadException->getMessage());
                }
            } elseif ($request->request->getBoolean('removeResource')) {
                $this->resourceStorage->removeAllForLesson($lesson, flush: true);
                $this->addFlash('success', sprintf('Lesson "%s" updated and its attached file was removed.', $lesson->getTitle()));

                return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
            }

            $this->addFlash('success', sprintf('Lesson "%s" updated.', $lesson->getTitle()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/lessons/{lessonId}/delete', name: 'curriculum_lesson_delete', requirements: ['id' => '\d+', 'sectionId' => '\d+', 'lessonId' => '\d+'], methods: ['POST'])]
    public function deleteCurriculumLesson(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        #[MapEntity(id: 'lessonId')] Lesson $lesson,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_lesson_delete_'.$lesson->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->curriculumManager->deleteLesson($course, $section, $lesson);
        $this->addFlash('success', 'Lesson deleted.');

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/lessons/{lessonId}/resource/delete', name: 'curriculum_lesson_resource_delete', requirements: ['id' => '\d+', 'sectionId' => '\d+', 'lessonId' => '\d+'], methods: ['POST'])]
    public function removeCurriculumLessonResource(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        #[MapEntity(id: 'lessonId')] Lesson $lesson,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_lesson_resource_delete_'.$lesson->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (
            $course->isDeleted()
            || $section->isDeleted()
            || $lesson->isDeleted()
            || $section->getCourse()?->getId() !== $course->getId()
            || $lesson->getSection()?->getId() !== $section->getId()
        ) {
            throw $this->createNotFoundException('Lesson not found in this course section.');
        }

        $this->resourceStorage->removeAllForLesson($lesson, flush: true);
        $this->addFlash('success', sprintf('Attached file removed from "%s".', $lesson->getTitle()));

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/lessons/{lessonId}/move', name: 'curriculum_lesson_move', requirements: ['id' => '\d+', 'sectionId' => '\d+', 'lessonId' => '\d+'], methods: ['POST'])]
    public function moveCurriculumLesson(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        #[MapEntity(id: 'lessonId')] Lesson $lesson,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_lesson_move_'.$lesson->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->curriculumManager->moveLesson($course, $section, $lesson, $request->request->getString('direction', 'up'));
        $this->addFlash('success', 'Lesson order updated.');

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/curriculum/sections/{sectionId}/lessons/{lessonId}/toggle-preview', name: 'curriculum_lesson_toggle_preview', requirements: ['id' => '\d+', 'sectionId' => '\d+', 'lessonId' => '\d+'], methods: ['POST'])]
    public function toggleLessonPreview(
        Course $course,
        #[MapEntity(id: 'sectionId')] CourseSection $section,
        #[MapEntity(id: 'lessonId')] Lesson $lesson,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('curriculum_lesson_preview_'.$lesson->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $isFreePreview = $this->curriculumManager->toggleFreePreview($course, $section, $lesson);
        $this->addFlash('success', sprintf('"%s" is %s.', $lesson->getTitle(), $isFreePreview ? 'now a free preview' : 'no longer a free preview'));

        return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
    }

    #[IsGranted(CourseVoter::EDIT, subject: 'course')]
    #[Route('/courses/{id}/submit', name: 'course_submit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function submitCourseForReview(Course $course, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('course_submit_'.$course->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $this->courseManager->submitForReview($course);
            $this->addFlash('success', sprintf(
                '"%s" has been submitted for review and is now pending moderation.',
                $course->getTitle(),
            ));
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $redirectTarget = $request->request->getString('_redirect');
        if ($redirectTarget === 'curriculum') {
            return $this->redirectToRoute('app_teacher_course_curriculum', ['id' => $course->getId()]);
        }
        if ($redirectTarget === 'dashboard') {
            return $this->redirectToRoute('app_teacher_dashboard');
        }

        return $this->redirectToRoute('app_teacher_section', ['section' => 'courses']);
    }

    #[Route('/{section}', name: 'section', requirements: ['section' => 'courses|notifications|sales|students|settings'], methods: ['GET'])]
    public function section(string $section, Request $request): Response
    {
        $context = $this->teacherViewContext($section, ucfirst(str_replace('-', ' ', $section)));
        $extra = [];

        if ($section === 'courses') {
            $changesRequestedReasons = [];
            foreach ($context['courses'] as $course) {
                if ($course->getId() !== null) {
                    $changesRequestedReasons[$course->getId()] = $this->courseManager->getLastModerationReason($course);
                }
            }

            $extra = [
                'teacherCourses' => $context['courses'],
                'changesRequestedReasons' => $changesRequestedReasons,
            ];
        } elseif (in_array($section, ['sales', 'students'], true) && $context['profile'] instanceof TeacherProfile) {
            $extra = [
                'teacherStats' => $this->statsProvider->getTeacherDashboardStats($context['profile']),
            ];
        }

        return $this->render('dashboard/teacher/index.html.twig', [
            ...$context,
            ...$extra,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function renderPage(string $section, array $extra = [], ?Request $request = null): Response
    {
        return $this->render('dashboard/teacher/index.html.twig', [
            ...$this->teacherViewContext($section, ucfirst(str_replace('-', ' ', $section))),
            ...$extra,
        ]);
    }

    /** @return array<string, mixed> */
    private function teacherViewContext(string $section, string $sectionTitle): array
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->profiles->findOneBy(['user' => $user]);
        $displayName = $profile instanceof TeacherProfile
            ? $this->statsProvider->getTeacherName($profile)
            : $user->getUserIdentifier();
        $initial = $profile instanceof TeacherProfile
            ? $this->statsProvider->getTeacherInitials($profile)
            : strtoupper(substr($user->getUserIdentifier(), 0, 1));
        $teacherPhotoUrl = $this->statsProvider->getTeacherPhotoUrl($profile instanceof TeacherProfile ? $profile : null);
        $teacherAvatarTone = $this->statsProvider->getTeacherAvatarTone(
            $profile instanceof TeacherProfile ? $profile : $user->getUserIdentifier(),
        );
        $courses = $profile instanceof TeacherProfile
            ? $this->courseManager->listActiveForTeacher($profile)
            : [];
        $verificationStatus = $profile instanceof TeacherProfile
            ? $this->statsProvider->getTeacherVerificationStatus($profile)
            : VerificationStatus::NOT_SUBMITTED->value;

        return [
            'section' => $section,
            'sectionTitle' => $sectionTitle,
            'profile' => $profile,
            'displayName' => $displayName,
            'initial' => $initial,
            'teacherPhotoUrl' => $teacherPhotoUrl,
            'teacherAvatarTone' => $teacherAvatarTone,
            'courses' => $courses,
            'verificationStatus' => $verificationStatus,
            'isVerified' => $profile instanceof TeacherProfile && $this->statsProvider->isTeacherVerified($profile),
        ];
    }
}
