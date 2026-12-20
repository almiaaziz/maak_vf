<?php

namespace App\Service;

use App\Entity\AdminProfile;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\UserRole;
use App\Enum\VerificationStatus;
use App\Repository\AdminProfileRepository;
use App\Repository\ParentProfileRepository;
use App\Repository\TeacherProfileRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Manages admin user search, filters, pagination, CRUD, suspend/reactivate, soft delete,
 * and self/last-super-admin safety guards.
 */
final readonly class AdminUserManagementService
{
    public const DEFAULT_PER_PAGE = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserRepository $users,
        private ParentProfileRepository $parentProfiles,
        private TeacherProfileRepository $teacherProfiles,
        private AdminProfileRepository $adminProfiles,
        private UserPasswordHasherInterface $passwordHasher,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{
     *     items: list<array<string, mixed>>,
     *     totalItems: int,
     *     totalPages: int,
     *     currentPage: int,
     *     perPage: int,
     * }
     */
    public function paginateUsers(
        ?string $query,
        ?string $role,
        ?string $status,
        int $page,
        User $actingAdmin,
        int $perPage = self::DEFAULT_PER_PAGE,
    ): array {
        $normalizedStatus = $status !== null && $status !== '' ? strtoupper(trim($status)) : null;
        $normalizedRole = $role !== null && $role !== '' ? strtoupper(trim($role)) : null;

        $users = $this->users->findFilteredUsers($normalizedStatus, $query);
        if ($normalizedRole !== null) {
            $users = array_values(array_filter(
                $users,
                static fn (User $user): bool => in_array($normalizedRole, $user->getRoles(), true),
            ));
        }

        $totalItems = count($users);
        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $currentPage = max(1, min($page, $totalPages));
        $offset = ($currentPage - 1) * $perPage;
        $pagedUsers = array_slice($users, $offset, $perPage);

        $pagedUserIds = array_values(array_filter(
            array_map(static fn (User $user): ?int => $user->getId(), $pagedUsers),
            static fn (?int $id): bool => $id !== null,
        ));

        $parentByUserId = [];
        $teacherByUserId = [];
        $adminByUserId = [];

        if ($pagedUserIds !== []) {
            $parentByUserId = $this->indexProfilesByUserId($this->parentProfiles->findBy(['user' => $pagedUserIds]));
            $teacherByUserId = $this->indexProfilesByUserId($this->teacherProfiles->findBy(['user' => $pagedUserIds]));
            $adminByUserId = $this->indexProfilesByUserId($this->adminProfiles->findBy(['user' => $pagedUserIds]));
        }

        $activeSuperAdminCount = $this->adminProfiles->countActiveSuperAdmins();

        $items = [];
        foreach ($pagedUsers as $user) {
            $userId = $user->getId();
            $row = [
                'user' => $user,
                'parentProfile' => $userId !== null ? ($parentByUserId[$userId] ?? null) : null,
                'teacherProfile' => $userId !== null ? ($teacherByUserId[$userId] ?? null) : null,
                'adminProfile' => $userId !== null ? ($adminByUserId[$userId] ?? null) : null,
            ];

            $items[] = $this->buildRowViewModel($row, $actingAdmin, $activeSuperAdminCount);
        }

        return [
            'items' => $items,
            'totalItems' => $totalItems,
            'totalPages' => $totalPages,
            'currentPage' => $currentPage,
            'perPage' => $perPage,
        ];
    }

    /**
     * @return array{
     *     firstName: string,
     *     lastName: string,
     *     email: string,
     *     role: string,
     *     isSuperAdmin: bool,
     *     temporaryPassword: string,
     * }
     */
    public function getFormData(User $user): array
    {
        $role = $this->primaryRole($user);
        [$firstName, $lastName] = $this->resolveNames(
            $user,
            $this->parentProfiles->findOneBy(['user' => $user]),
            $this->teacherProfiles->findOneBy(['user' => $user]),
            $adminProfile = $this->adminProfiles->findOneBy(['user' => $user]),
        );

        return [
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => (string) $user->getEmail(),
            'role' => $role,
            'isSuperAdmin' => $adminProfile instanceof AdminProfile && (bool) $adminProfile->isSuperAdmin(),
            'temporaryPassword' => '',
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createUser(array $data): User
    {
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        if ($this->users->findOneBy(['email' => $email]) instanceof User) {
            throw new \InvalidArgumentException(sprintf('An account with email "%s" already exists.', $email));
        }

        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $role = (string) ($data['role'] ?? UserRole::ROLE_PARENT->value);
        $plainPassword = (string) ($data['temporaryPassword'] ?? '');
        $isSuperAdmin = (bool) ($data['isSuperAdmin'] ?? false);

        $now = new \DateTimeImmutable();

        $user = (new User())
            ->setEmail($email)
            ->setRoles([$role])
            ->setStatus(AccountStatus::STATUS_ACTIVE->value)
            ->setEmailVerifiedAt($now)
            ->setTermsAcceptedAt($now)
            ->setCreatedAt($now);

        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        $this->entityManager->persist($user);

        $this->syncProfileForRole($user, $role, $firstName, $lastName, $isSuperAdmin);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'USER_CREATED',
            entityType: 'User',
            entityId: $user->getId(),
            before: null,
            after: [
                'email' => $user->getEmail(),
                'role' => $role,
                'status' => $user->getStatus(),
            ],
        );

        return $user;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateUser(User $user, array $data, User $actingAdmin): void
    {
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $existing = $this->users->findOneBy(['email' => $email]);
        if ($existing instanceof User && $existing->getId() !== $user->getId()) {
            throw new \InvalidArgumentException(sprintf('Another account already uses "%s".', $email));
        }

        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $newRole = (string) ($data['role'] ?? $this->primaryRole($user));
        $newSuperAdmin = $newRole === UserRole::ROLE_ADMIN->value && (bool) ($data['isSuperAdmin'] ?? false);
        $plainPassword = (string) ($data['temporaryPassword'] ?? '');

        if ($user->getId() === $actingAdmin->getId() && $newRole !== UserRole::ROLE_ADMIN->value) {
            throw new \DomainException('You cannot remove your own administrator role.');
        }

        if ($this->isActiveSuperAdmin($user) && (!$newSuperAdmin || $newRole !== UserRole::ROLE_ADMIN->value)) {
            if ($this->adminProfiles->countActiveSuperAdmins() <= 1) {
                throw new \DomainException('Cannot demote the last active super administrator.');
            }
        }

        $oldEmail = $user->getEmail();
        $oldRole = $this->primaryRole($user);
        $oldSuperAdmin = $this->isActiveSuperAdmin($user);

        $user
            ->setEmail($email)
            ->setRoles([$newRole])
            ->setUpdatedAt(new \DateTimeImmutable());

        if ($plainPassword !== '') {
            $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        }

        $this->syncProfileForRole($user, $newRole, $firstName, $lastName, $newSuperAdmin);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'USER_UPDATED',
            entityType: 'User',
            entityId: $user->getId(),
            before: [
                'email' => $oldEmail,
                'role' => $oldRole,
                'isSuperAdmin' => $oldSuperAdmin,
            ],
            after: [
                'email' => $user->getEmail(),
                'role' => $newRole,
                'isSuperAdmin' => $newSuperAdmin,
                'passwordChanged' => $plainPassword !== '',
            ],
            actor: $actingAdmin,
        );
    }

    public function toggleStatus(User $targetUser, User $actingAdmin): string
    {
        if ($targetUser->getDeletedAt() !== null || $targetUser->getStatus() === AccountStatus::STATUS_DELETED->value) {
            throw new \DomainException('Deleted accounts cannot be suspended or reactivated.');
        }

        $oldStatus = $targetUser->getStatus();

        if ($targetUser->getStatus() === AccountStatus::STATUS_SUSPENDED->value) {
            $targetUser
                ->setStatus(AccountStatus::STATUS_ACTIVE->value)
                ->setUpdatedAt(new \DateTimeImmutable());
            $this->entityManager->flush();

            $this->auditLogger->log(
                action: 'USER_REACTIVATED',
                entityType: 'User',
                entityId: $targetUser->getId(),
                before: ['status' => $oldStatus],
                after: ['status' => AccountStatus::STATUS_ACTIVE->value, 'email' => $targetUser->getEmail()],
                actor: $actingAdmin,
            );

            return AccountStatus::STATUS_ACTIVE->value;
        }

        if ($targetUser->getId() === $actingAdmin->getId()) {
            throw new \DomainException('You cannot suspend your own account.');
        }

        if ($this->isActiveSuperAdmin($targetUser) && $this->adminProfiles->countActiveSuperAdmins() <= 1) {
            throw new \DomainException('Cannot suspend the last active super administrator.');
        }

        $targetUser
            ->setStatus(AccountStatus::STATUS_SUSPENDED->value)
            ->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'USER_SUSPENDED',
            entityType: 'User',
            entityId: $targetUser->getId(),
            before: ['status' => $oldStatus],
            after: ['status' => AccountStatus::STATUS_SUSPENDED->value, 'email' => $targetUser->getEmail()],
            actor: $actingAdmin,
        );

        return AccountStatus::STATUS_SUSPENDED->value;
    }

    public function softDelete(User $targetUser, User $actingAdmin): void
    {
        if ($targetUser->getDeletedAt() !== null || $targetUser->getStatus() === AccountStatus::STATUS_DELETED->value) {
            throw new \DomainException('This account is already deleted.');
        }

        if ($targetUser->getId() === $actingAdmin->getId()) {
            throw new \DomainException('You cannot delete your own account.');
        }

        if ($this->isActiveSuperAdmin($targetUser) && $this->adminProfiles->countActiveSuperAdmins() <= 1) {
            throw new \DomainException('Cannot delete the last active super administrator.');
        }

        $oldStatus = $targetUser->getStatus();
        $now = new \DateTimeImmutable();
        $targetUser
            ->setStatus(AccountStatus::STATUS_DELETED->value)
            ->setDeletedAt($now)
            ->setUpdatedAt($now);

        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'USER_DELETED',
            entityType: 'User',
            entityId: $targetUser->getId(),
            before: ['status' => $oldStatus, 'deletedAt' => null],
            after: [
                'status' => AccountStatus::STATUS_DELETED->value,
                'email' => $targetUser->getEmail(),
                'deletedAt' => $now->format(\DateTimeInterface::ATOM),
            ],
            actor: $actingAdmin,
        );
    }

    public function isActiveSuperAdmin(User $user): bool
    {
        if ($user->getDeletedAt() !== null) {
            return false;
        }

        if (in_array($user->getStatus(), [AccountStatus::STATUS_SUSPENDED->value, AccountStatus::STATUS_DELETED->value], true)) {
            return false;
        }

        if (!in_array(UserRole::ROLE_ADMIN->value, $user->getRoles(), true)) {
            return false;
        }

        $adminProfile = $this->adminProfiles->findOneBy(['user' => $user]);

        return $adminProfile instanceof AdminProfile && (bool) $adminProfile->isSuperAdmin();
    }

    /**
     * @param array{
     *     user: User,
     *     parentProfile: ?ParentProfile,
     *     teacherProfile: ?TeacherProfile,
     *     adminProfile: ?AdminProfile,
     * } $row
     *
     * @return array<string, mixed>
     */
    private function buildRowViewModel(array $row, User $actingAdmin, int $activeSuperAdminCount): array
    {
        $user = $row['user'];
        $parent = $row['parentProfile'];
        $teacher = $row['teacherProfile'];
        $admin = $row['adminProfile'];

        $role = $this->primaryRole($user);
        [$firstName, $lastName] = $this->resolveNames($user, $parent, $teacher, $admin);
        $fullName = trim($firstName.' '.$lastName) ?: (string) $user->getEmail();
        $status = $user->getDeletedAt() !== null
            ? AccountStatus::STATUS_DELETED->value
            : ((string) ($user->getStatus() ?? AccountStatus::STATUS_PENDING_VERIFICATION->value));

        $isSelf = $user->getId() === $actingAdmin->getId();
        $isSuperAdmin = $admin instanceof AdminProfile && (bool) $admin->isSuperAdmin() && $role === UserRole::ROLE_ADMIN->value;
        $isLastActiveSuperAdmin = $isSuperAdmin
            && $user->getDeletedAt() === null
            && !in_array($status, [AccountStatus::STATUS_SUSPENDED->value, AccountStatus::STATUS_DELETED->value], true)
            && $activeSuperAdminCount <= 1;

        $isDeleted = $status === AccountStatus::STATUS_DELETED->value;
        $isSuspended = $status === AccountStatus::STATUS_SUSPENDED->value;

        $suspendGuardReason = null;
        $canSuspendOrReactivate = true;
        if ($isDeleted) {
            $canSuspendOrReactivate = false;
            $suspendGuardReason = 'Deleted accounts cannot be reactivated.';
        } elseif (!$isSuspended && $isSelf) {
            $canSuspendOrReactivate = false;
            $suspendGuardReason = 'You cannot suspend your own account.';
        } elseif (!$isSuspended && $isLastActiveSuperAdmin) {
            $canSuspendOrReactivate = false;
            $suspendGuardReason = 'Cannot suspend the last super admin.';
        }

        $deleteGuardReason = null;
        $canDelete = true;
        if ($isDeleted) {
            $canDelete = false;
            $deleteGuardReason = 'Already deleted.';
        } elseif ($isSelf) {
            $canDelete = false;
            $deleteGuardReason = 'You cannot delete your own account.';
        } elseif ($isLastActiveSuperAdmin) {
            $canDelete = false;
            $deleteGuardReason = 'Cannot delete the last super admin.';
        }

        return [
            'id' => $user->getId(),
            'firstName' => $firstName,
            'lastName' => $lastName,
            'fullName' => $fullName,
            'email' => (string) $user->getEmail(),
            'role' => $role,
            'roleLabel' => $this->roleLabel($role),
            'isSuperAdmin' => $isSuperAdmin,
            'status' => $status,
            'createdAt' => $user->getCreatedAt(),
            'canSuspendOrReactivate' => $canSuspendOrReactivate,
            'canDelete' => $canDelete,
            'suspendGuardReason' => $suspendGuardReason,
            'deleteGuardReason' => $deleteGuardReason,
        ];
    }

    private function syncProfileForRole(
        User $user,
        string $role,
        string $firstName,
        string $lastName,
        bool $isSuperAdmin,
    ): void {
        if ($role === UserRole::ROLE_ADMIN->value) {
            $profile = $this->adminProfiles->findOneBy(['user' => $user]) ?? new AdminProfile();
            $profile
                ->setUser($user)
                ->setDisplayName(trim($firstName.' '.$lastName) ?: (string) $user->getEmail())
                ->setMfaEnabled((bool) ($profile->isMfaEnabled() ?? false))
                ->setIsSuperAdmin($isSuperAdmin);
            $this->entityManager->persist($profile);

            return;
        }

        if ($role === UserRole::ROLE_TEACHER->value) {
            $profile = $this->teacherProfiles->findOneBy(['user' => $user]);
            if (!$profile instanceof TeacherProfile) {
                $profile = (new TeacherProfile())
                    ->setUser($user)
                    ->setUniversity('')
                    ->setFieldOfStudy('')
                    ->setPhone('')
                    ->setAcademicDegree('')
                    ->setVerificationStatus(VerificationStatus::NOT_SUBMITTED->value);
            }
            $profile
                ->setFirstName($firstName)
                ->setLastName($lastName);
            $this->entityManager->persist($profile);

            return;
        }

        $profile = $this->parentProfiles->findOneBy(['user' => $user]);
        if (!$profile instanceof ParentProfile) {
            $profile = (new ParentProfile())
                ->setUser($user)
                ->setPhone('')
                ->setPreferredLanguage('en')
                ->setMaxStudents(3);
        }
        $profile
            ->setFirstName($firstName)
            ->setLastName($lastName);
        $this->entityManager->persist($profile);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveNames(
        User $user,
        ?ParentProfile $parent,
        ?TeacherProfile $teacher,
        ?AdminProfile $admin,
    ): array {
        $role = $this->primaryRole($user);

        if ($role === UserRole::ROLE_ADMIN->value && $admin instanceof AdminProfile) {
            return $this->splitDisplayName((string) $admin->getDisplayName());
        }

        if ($role === UserRole::ROLE_TEACHER->value && $teacher instanceof TeacherProfile) {
            return [(string) $teacher->getFirstName(), (string) $teacher->getLastName()];
        }

        if ($parent instanceof ParentProfile) {
            return [(string) $parent->getFirstName(), (string) $parent->getLastName()];
        }

        if ($teacher instanceof TeacherProfile) {
            return [(string) $teacher->getFirstName(), (string) $teacher->getLastName()];
        }

        if ($admin instanceof AdminProfile) {
            return $this->splitDisplayName((string) $admin->getDisplayName());
        }

        return [(string) $user->getEmail(), ''];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitDisplayName(string $displayName): array
    {
        $trimmed = trim($displayName);
        if ($trimmed === '') {
            return ['', ''];
        }

        $parts = preg_split('/\s+/', $trimmed, 2);

        return [$parts[0] ?? $trimmed, $parts[1] ?? ''];
    }

    private function primaryRole(User $user): string
    {
        $role = $user->getRoles();
        foreach ([UserRole::ROLE_ADMIN->value, UserRole::ROLE_TEACHER->value, UserRole::ROLE_PARENT->value] as $candidate) {
            if (in_array($candidate, $role, true)) {
                return $candidate;
            }
        }

        return UserRole::ROLE_PARENT->value;
    }

    /**
     * Indexes a list of ParentProfile/TeacherProfile/AdminProfile entities by User ID.
     *
     * @template T of ParentProfile|TeacherProfile|AdminProfile
     *
     * @param list<T> $profiles
     *
     * @return array<int, T>
     */
    private function indexProfilesByUserId(array $profiles): array
    {
        $indexed = [];
        foreach ($profiles as $profile) {
            $userId = $profile->getUser()?->getId();
            if ($userId !== null) {
                $indexed[$userId] = $profile;
            }
        }

        return $indexed;
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            UserRole::ROLE_ADMIN->value => 'Admin',
            UserRole::ROLE_TEACHER->value => 'Teacher',
            default => 'Parent',
        };
    }
}
