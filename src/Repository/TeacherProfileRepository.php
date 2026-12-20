<?php

namespace App\Repository;

use App\Entity\TeacherProfile;
use App\Enum\VerificationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeacherProfile>
 */
class TeacherProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeacherProfile::class);
    }

    public function countVerified(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.verificationStatus = :status')
            ->setParameter('status', VerificationStatus::VERIFIED->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<TeacherProfile>
     */
    public function findVerifiedRecent(int $limit = 3): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.verificationStatus = :status')
            ->setParameter('status', VerificationStatus::VERIFIED->value)
            ->orderBy('t.verifiedAt', 'DESC')
            ->addOrderBy('t.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<TeacherProfile>
     */
    public function findByVerificationStatus(VerificationStatus $status): array
    {
        return $this->createQueryBuilder('t')
            ->innerJoin('t.user', 'u')
            ->addSelect('u')
            ->andWhere('t.verificationStatus = :status')
            ->andWhere('u.deletedAt IS NULL')
            ->setParameter('status', $status->value)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countPendingVerification(): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->innerJoin('t.user', 'u')
            ->andWhere('t.verificationStatus = :status')
            ->andWhere('u.deletedAt IS NULL')
            ->setParameter('status', VerificationStatus::PENDING->value)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
