<?php

namespace App\Security\Voter;

use App\Entity\Course;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\UserRole;
use App\Repository\TeacherProfileRepository;
use App\Service\TeacherStatsProvider;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, ?Course>
 */
final class CourseVoter extends Voter
{
    public const CREATE = 'COURSE_CREATE';
    public const EDIT = 'COURSE_EDIT';
    public const DELETE = 'COURSE_DELETE';

    public function __construct(
        private readonly TeacherProfileRepository $profiles,
        private readonly TeacherStatsProvider $statsProvider,
    ) {}

    public function supportsAttribute(string $attribute): bool
    {
        return in_array($attribute, [self::CREATE, self::EDIT, self::DELETE], true);
    }

    public function supportsType(string $subjectType): bool
    {
        return in_array($subjectType, ['null', Course::class], true);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        if ($attribute === self::CREATE) {
            return $subject === null;
        }

        return in_array($attribute, [self::EDIT, self::DELETE], true)
            && $subject instanceof Course;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if (!in_array(UserRole::ROLE_TEACHER->value, $user->getRoles(), true)) {
            $vote?->addReason('Only teacher accounts can manage courses.');

            return false;
        }

        $profile = $this->profiles->findOneBy(['user' => $user]);
        if (!$profile instanceof TeacherProfile) {
            $vote?->addReason('A teacher profile is required.');

            return false;
        }

        if ($attribute === self::CREATE) {
            if (!$this->statsProvider->isTeacherVerified($profile)) {
                $vote?->addReason('Your teacher account must be verified before creating courses.');

                return false;
            }

            return true;
        }

        if ($subject instanceof Course && $subject->getTeacher()?->getId() === $profile->getId()) {
            return true;
        }

        $vote?->addReason('You can only modify or delete courses you own.');

        return false;
    }
}
