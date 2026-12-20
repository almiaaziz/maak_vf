<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\TeacherProfile;
use App\Enum\CourseStatus;
use App\Enum\VerificationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Course>
 */
class CourseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Course::class);
    }

    /**
     * @return list<Course>
     */
    public function findActiveByTeacher(TeacherProfile $teacher): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.teacher = :teacher')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('teacher', $teacher)
            ->orderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Course>
     */
    public function findPublishedByVerifiedTeachers(): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('t')
            ->innerJoin('c.teacher', 't')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('t.verificationStatus = :verificationStatus')
            ->setParameter('status', CourseStatus::PUBLISHED)
            ->setParameter('verificationStatus', VerificationStatus::VERIFIED->value)
            ->orderBy('c.publishedAt', 'DESC')
            ->addOrderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Course>
     */
    public function findPublishedAll(): array
    {
        return $this->findPublishedByVerifiedTeachers();
    }

    /**
     * @return list<Course>
     */
    public function findPublishedByTeacher(TeacherProfile $teacher): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin('c.teacher', 't')
            ->andWhere('c.teacher = :teacher')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('t.verificationStatus = :verificationStatus')
            ->setParameter('teacher', $teacher)
            ->setParameter('status', CourseStatus::PUBLISHED)
            ->setParameter('verificationStatus', VerificationStatus::VERIFIED->value)
            ->orderBy('c.publishedAt', 'DESC')
            ->addOrderBy('c.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOnePublishedByVerifiedTeacher(int $id): ?Course
    {
        return $this->createQueryBuilder('c')
            ->addSelect('t')
            ->innerJoin('c.teacher', 't')
            ->andWhere('c.id = :id')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('t.verificationStatus = :verificationStatus')
            ->setParameter('id', $id)
            ->setParameter('status', CourseStatus::PUBLISHED)
            ->setParameter('verificationStatus', VerificationStatus::VERIFIED->value)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOnePublished(int $id): ?Course
    {
        return $this->findOnePublishedByVerifiedTeacher($id);
    }

    public function countPublishedByVerifiedTeachers(): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->innerJoin('c.teacher', 't')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('t.verificationStatus = :verificationStatus')
            ->setParameter('status', CourseStatus::PUBLISHED)
            ->setParameter('verificationStatus', VerificationStatus::VERIFIED->value)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countPublished(): int
    {
        return $this->countPublishedByVerifiedTeachers();
    }
}
