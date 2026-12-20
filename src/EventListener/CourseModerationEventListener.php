<?php

namespace App\EventListener;

use App\Entity\AdminProfile;
use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Enum\CourseStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\Attribute\AsTransitionListener;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Records a CourseModerationEvent whenever any transition runs on the course_moderation workflow.
 */
final readonly class CourseModerationEventListener
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    #[AsTransitionListener(workflow: 'course_moderation')]
    public function __invoke(TransitionEvent $event): void
    {
        $course = $event->getSubject();
        $transition = $event->getTransition();

        if (!$course instanceof Course || $transition === null) {
            return;
        }

        $toPlace = $transition->getTos()[0] ?? null;
        if (!is_string($toPlace)) {
            return;
        }

        $fromStatus = $course->getStatus();
        $toStatus = CourseStatus::from($toPlace);
        $context = $event->getContext();

        $action = is_string($context['action'] ?? null) && $context['action'] !== ''
            ? $context['action']
            : $transition->getName();
        $reason = is_string($context['reason'] ?? null) ? $context['reason'] : null;
        $admin = ($context['admin'] ?? null) instanceof AdminProfile ? $context['admin'] : null;

        $moderationEvent = CourseModerationEvent::recordEvent(
            course: $course,
            fromStatus: $fromStatus,
            toStatus: $toStatus,
            action: $action,
            reason: $reason,
            admin: $admin,
        );

        if ($this->entityManager->contains($course)) {
            $this->entityManager->persist($moderationEvent);
        }
    }
}
