<?php

namespace App\Security;

use App\Entity\User;
use App\Enum\AccountStatus;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if ($user->getDeletedAt() !== null || $user->getStatus() === AccountStatus::STATUS_DELETED->value) {
            throw new CustomUserMessageAccountStatusException(
                'Your account has been deleted and can no longer sign in.'
            );
        }

        if ($user->getStatus() === AccountStatus::STATUS_SUSPENDED->value) {
            throw new CustomUserMessageAccountStatusException(
                'Your account has been suspended. Please contact MAAK support.'
            );
        }

        if ($user->getStatus() === AccountStatus::STATUS_DISABLED->value) {
            throw new CustomUserMessageAccountStatusException(
                'Your account is currently disabled.'
            );
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
