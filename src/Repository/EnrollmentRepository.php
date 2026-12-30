<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\Enrollment;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Enrollment>
 */
class EnrollmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Enrollment::class);
    }

    public function isEnrolled(ParentProfile $parent, Course $course): bool
    {
        return $this->findOneBy(['parent' => $parent, 'course' => $course]) !== null;
    }

    /**
     * @return list<Enrollment>
     */
    public function findForParent(ParentProfile $parent): array
    {
        return $this->createQueryBuilder('e')
            ->addSelect('c')
            ->join('e.course', 'c')
            ->andWhere('e.parent = :parent')
            ->setParameter('parent', $parent)
            ->orderBy('e.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    
    /**
     * Number of enrollments (purchased courses) across the teacher's active courses.
     */
    public function countForTeacher(TeacherProfile $teacher): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->join('e.course', 'c')
            ->andWhere('c.teacher = :teacher')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('teacher', $teacher)
            ->getQuery()
            ->getSingleScalarResult();
    }
}