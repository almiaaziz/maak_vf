<?php

namespace App\EventListener;

use App\Entity\Course;
use App\Repository\CourseSectionRepository;
use App\Repository\LessonRepository;
use Symfony\Component\Workflow\Attribute\AsGuardListener;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\TransitionBlocker;

final readonly class CourseSubmissionGuardListener
{
    public function __construct(
        private CourseSectionRepository $sections,
        private LessonRepository $lessons,
    ) {}

    #[AsGuardListener(workflow: 'course_moderation', transition: 'submit_for_review')]
    public function __invoke(GuardEvent $event): void
    {
        $course = $event->getSubject();
        if (!$course instanceof Course) {
            return;
        }

        if ($course->isDeleted()) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'Archived or deleted courses cannot be submitted for review.',
                'course_deleted',
            ));

            return;
        }

        if (trim((string) $course->getTitle()) === '') {
            $event->addTransitionBlocker(new TransitionBlocker(
                'Add a course title before submitting for review.',
                'missing_title',
            ));
        }

        if (trim((string) $course->getDescription()) === '') {
            $event->addTransitionBlocker(new TransitionBlocker(
                'Add a full course description before submitting for review.',
                'missing_description',
            ));
        }

        if ($course->getPriceMinor() === null || $course->getPriceMinor() <= 0) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'Set a course price greater than 0 before submitting for review.',
                'missing_price',
            ));
        }

        if (!$this->hasSectionWithLesson($course)) {
            $event->addTransitionBlocker(new TransitionBlocker(
                'Add at least one section containing at least one lesson before submitting for review.',
                'missing_curriculum',
            ));
        }
    }

    private function hasSectionWithLesson(Course $course): bool
    {
        foreach ($this->sections->findActiveByCourse($course) as $section) {
            if ($this->lessons->findActiveBySection($section) !== []) {
                return true;
            }
        }

        return false;
    }
}
