<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\CourseSection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CourseSection>
 */
class CourseSectionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseSection::class);
    }

    /**
     * @return list<CourseSection>
     */
    public function findActiveByCourse(Course $course): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.course = :course')
            ->andWhere('s.deletedAt IS NULL')
            ->setParameter('course', $course)
            ->orderBy('s.position', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
