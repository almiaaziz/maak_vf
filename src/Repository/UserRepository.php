<?php

namespace App\Repository;

use App\Entity\AdminProfile;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    public function countNonDeleted(): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.deletedAt IS NULL')
            ->andWhere('u.status != :deleted')
            ->setParameter('deleted', AccountStatus::STATUS_DELETED->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Returns matching User entities (one item per user) for admin user listing.
     *
     * @return list<User>
     */
    public function findFilteredUsers(?string $status = null, ?string $query = null): array
    {
        $qb = $this->createQueryBuilder('u')
            ->orderBy('u.createdAt', 'DESC')
            ->addOrderBy('u.id', 'DESC');

        if ($status !== null && $status !== '') {
            $qb->andWhere('u.status = :status')
                ->setParameter('status', $status);
        }

        $cleanQuery = trim((string) $query);
        if ($cleanQuery !== '') {
            $qb
                ->leftJoin(ParentProfile::class, 'pp', 'WITH', 'pp.user = u')
                ->leftJoin(TeacherProfile::class, 'tp', 'WITH', 'tp.user = u')
                ->leftJoin(AdminProfile::class, 'ap', 'WITH', 'ap.user = u')
                ->andWhere(
                    $qb->expr()->orX(
                        'LOWER(u.email) LIKE :q',
                        'LOWER(pp.firstName) LIKE :q',
                        'LOWER(pp.lastName) LIKE :q',
                        'LOWER(tp.firstName) LIKE :q',
                        'LOWER(tp.lastName) LIKE :q',
                        'LOWER(ap.displayName) LIKE :q',
                    )
                )
                ->setParameter('q', '%'.mb_strtolower($cleanQuery).'%');
        }

        return $qb->getQuery()->getResult();
    }
}
