<?php

namespace App\Repository;

use App\Entity\CourseSection;
use App\Entity\Lesson;
use App\Enum\CourseStatus;
use App\Enum\VerificationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Lesson>
 */
class LessonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Lesson::class);
    }

    /**
     * @return list<Lesson>
     */
    public function findActiveBySection(CourseSection $section): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.section = :section')
            ->andWhere('l.deletedAt IS NULL')
            ->setParameter('section', $section)
            ->orderBy('l.position', 'ASC')
            ->addOrderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countPublishedByVerifiedTeachers(): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COUNT(l.id)')
            ->innerJoin('l.section', 's')
            ->innerJoin('s.course', 'c')
            ->innerJoin('c.teacher', 't')
            ->andWhere('l.deletedAt IS NULL')
            ->andWhere('s.deletedAt IS NULL')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('c.status = :status')
            ->andWhere('t.verificationStatus = :verificationStatus')
            ->setParameter('status', CourseStatus::PUBLISHED)
            ->setParameter('verificationStatus', VerificationStatus::VERIFIED->value)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
