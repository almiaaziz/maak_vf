<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Course;
use App\Entity\CourseResource;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\CourseStatus;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Repository\EnrollmentRepository;
use App\Repository\ParentProfileRepository;
use App\Repository\TeacherProfileRepository;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Controls access to uploaded lesson resources stored outside public/.
 *
 * Allows:
 * - Anyone (even anonymous) for free-preview lessons of PUBLISHED courses by VERIFIED teachers
 * - ROLE_ADMIN (moderation and platform support)
 * - Owner teacher of the lesson's course
 * - A parent who has an Enrollment on the course (they bought it)
 *
 * Phase 4 will extend this for students (children) once the Student entity exists.
 *
 * @extends Voter<string, CourseResource>
 */
final class CourseResourceVoter extends Voter
{
    public const string VIEW = 'COURSE_RESOURCE_VIEW';

    public function __construct(
        private readonly TeacherProfileRepository $teacherProfiles,
        private readonly ParentProfileRepository $parentProfiles,
        private readonly EnrollmentRepository $enrollments,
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

        // Free preview: open to everybody, logged in or not.
        if ($lesson->isFreePreview() && $this->isPubliclyAvailable($course)) {
            return true;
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

            if (!$course->isDeleted() && in_array(UserRole::ROLE_PARENT->value, $roles, true)) {
                $parent = $this->parentProfiles->findOneBy(['user' => $user]);
                if ($parent instanceof ParentProfile && $this->enrollments->isEnrolled($parent, $course)) {
                    return true;
                }
            }
        }

        $vote?->addReason('You are not authorized to access this lesson resource.');

        return false;
    }

    private function isPubliclyAvailable(Course $course): bool
    {
        return !$course->isDeleted()
            && $course->getStatus() === CourseStatus::PUBLISHED
            && $course->getTeacher()?->getVerificationStatus() === VerificationStatus::VERIFIED->value;
    }
}