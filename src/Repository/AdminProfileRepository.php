<?php

namespace App\Repository;

use App\Entity\AdminProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\UserRole;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AdminProfile>
 */
class AdminProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AdminProfile::class);
    }

    public function countActiveSuperAdmins(): int
    {
        /** @var list<AdminProfile> $profiles */
        $profiles = $this->createQueryBuilder('a')
            ->innerJoin('a.user', 'u')
            ->addSelect('u')
            ->andWhere('a.isSuperAdmin = :super')
            ->andWhere('u.deletedAt IS NULL')
            ->andWhere('u.status NOT IN (:blocked)')
            ->setParameter('super', true)
            ->setParameter('blocked', [
                AccountStatus::STATUS_SUSPENDED->value,
                AccountStatus::STATUS_DELETED->value,
            ])
            ->getQuery()
            ->getResult();

        $count = 0;
        foreach ($profiles as $profile) {
            $user = $profile->getUser();
            if ($user instanceof User && in_array(UserRole::ROLE_ADMIN->value, $user->getRoles(), true)) {
                ++$count;
            }
        }

        return $count;
    }
}
