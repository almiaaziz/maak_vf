<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\CourseResource;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\UserRole;
use App\Repository\TeacherProfileRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Controls access to uploaded lesson resources stored outside public/.
 *
 * Currently allows:
 * - ROLE_ADMIN (moderation and platform support)
 * - Owner teacher of the lesson's course
 *
 * Phase 3 will extend this voter to allow enrolled students and free-preview
 * lessons on published courses from verified teachers.
 *
 * @extends Voter<string, CourseResource>
 */
final class CourseResourceVoter extends Voter
{
    public const string VIEW = 'COURSE_RESOURCE_VIEW';

    public function __construct(
        private readonly TeacherProfileRepository $teacherProfiles,
    ) {}

    public function supportsAttribute(string $attribute): bool
    {
        return $attribute === self::VIEW;
    }

    public function supportsType(string $subjectType): bool
    {
        return $subjectType === CourseResource::class;
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::VIEW && $subject instanceof CourseResource;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (!$subject instanceof CourseResource) {
            return false;
        }

        $lesson = $subject->getLesson();
        $section = $lesson?->getSection();
        $course = $section?->getCourse();

        if (
            $lesson === null
            || $section === null
            || $course === null
            || $lesson->isDeleted()
            || $section->isDeleted()
        ) {
            $vote?->addReason('Resource is not attached to an active course lesson.');

            return false;
        }

        $user = $token->getUser();
        if ($user instanceof User) {
            $roles = $user->getRoles();

            if (in_array(UserRole::ROLE_ADMIN->value, $roles, true)) {
                return true;
            }

            if (!$course->isDeleted() && in_array(UserRole::ROLE_TEACHER->value, $roles, true)) {
                $teacherProfile = $this->teacherProfiles->findOneBy(['user' => $user]);
                if (
                    $teacherProfile instanceof TeacherProfile
                    && $course->getTeacher()?->getId() !== null
                    && $teacherProfile->getId() === $course->getTeacher()->getId()
                ) {
                    return true;
                }
            }
        }

        // Phase 3 extension point: allow free-preview lessons on PUBLISHED courses
        // from VERIFIED teachers, and allow enrolled students with an active Enrollment.

        $vote?->addReason('You are not authorized to access this lesson resource.');

        return false;
    }
}
