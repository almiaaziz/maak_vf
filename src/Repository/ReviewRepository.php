<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\ParentProfile;
use App\Entity\TeacherProfile;
use App\Entity\Review;
use App\Enum\ReviewStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Review>
 */
class ReviewRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Review::class);
    }

    /**
     * @return list<Review>
     */
    public function findApprovedByCourse(Course $course): array
    {
        return $this->findBy(
            ['course' => $course, 'status' => ReviewStatus::APPROVED],
            ['createdAt' => 'DESC'],
        );
    }

    public function findOneByParentAndCourse(ParentProfile $parent, Course $course): ?Review
    {
        return $this->findOneBy(['parent' => $parent, 'course' => $course]);
    }

    /**
     * @return list<Review>
     */
    public function findForModeration(?ReviewStatus $status = null): array
    {
        $criteria = $status !== null ? ['status' => $status] : [];

        return $this->findBy($criteria, ['createdAt' => 'DESC']);
    }

    
    /**
     * Approved reviews only: average rating (null when none) and review count.
     *
     * @return array{average: ?float, count: int}
     */
    public function getRatingSummaryForCourse(Course $course): array
    {
        $row = $this->createQueryBuilder('r')
            ->select('AVG(r.rating) AS avgRating', 'COUNT(r.id) AS reviewCount')
            ->andWhere('r.course = :course')
            ->andWhere('r.status = :status')
            ->setParameter('course', $course)
            ->setParameter('status', ReviewStatus::APPROVED)
            ->getQuery()
            ->getSingleResult();

        $count = (int) $row['reviewCount'];

        return [
            'average' => $count > 0 ? round((float) $row['avgRating'], 1) : null,
            'count' => $count,
        ];
    }

    /**
     * Approved reviews across all the active courses of a teacher.
     *
     * @return array{average: ?float, count: int}
     */
    public function getRatingSummaryForTeacher(TeacherProfile $teacher): array
    {
        $row = $this->createQueryBuilder('r')
            ->select('AVG(r.rating) AS avgRating', 'COUNT(r.id) AS reviewCount')
            ->join('r.course', 'c')
            ->andWhere('c.teacher = :teacher')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('r.status = :status')
            ->setParameter('teacher', $teacher)
            ->setParameter('status', ReviewStatus::APPROVED)
            ->getQuery()
            ->getSingleResult();

        $count = (int) $row['reviewCount'];

        return [
            'average' => $count > 0 ? round((float) $row['avgRating'], 1) : null,
            'count' => $count,
        ];
    }
}