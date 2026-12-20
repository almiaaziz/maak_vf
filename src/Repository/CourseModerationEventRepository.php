<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\CourseModerationEvent;
use App\Enum\CourseStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CourseModerationEvent>
 */
class CourseModerationEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseModerationEvent::class);
    }

    /**
     * @return list<CourseModerationEvent>
     */
    public function findForCourse(Course $course): array
    {
        if ($course->getId() === null) {
            return [];
        }

        return $this->createQueryBuilder('e')
            ->leftJoin('e.admin', 'a')
            ->addSelect('a')
            ->andWhere('e.course = :course')
            ->setParameter('course', $course)
            ->orderBy('e.createdAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findLatestForCourse(Course $course): ?CourseModerationEvent
    {
        if ($course->getId() === null) {
            return null;
        }

        return $this->createQueryBuilder('e')
            ->leftJoin('e.admin', 'a')
            ->addSelect('a')
            ->andWhere('e.course = :course')
            ->setParameter('course', $course)
            ->orderBy('e.createdAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findLatestForCourseAndStatus(Course $course, CourseStatus $toStatus): ?CourseModerationEvent
    {
        if ($course->getId() === null) {
            return null;
        }

        return $this->createQueryBuilder('e')
            ->leftJoin('e.admin', 'a')
            ->addSelect('a')
            ->andWhere('e.course = :course')
            ->andWhere('e.toStatus = :toStatus')
            ->setParameter('course', $course)
            ->setParameter('toStatus', $toStatus)
            ->orderBy('e.createdAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
