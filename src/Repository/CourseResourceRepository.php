<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CourseResource;
use App\Entity\Lesson;
use App\Enum\ResourceStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CourseResource>
 */
class CourseResourceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CourseResource::class);
    }

    /**
     * @return list<CourseResource>
     */
    public function findByLesson(Lesson $lesson): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.lesson = :lesson')
            ->setParameter('lesson', $lesson)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findLatestReadyForLesson(Lesson $lesson): ?CourseResource
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.lesson = :lesson')
            ->andWhere('r.status = :status')
            ->setParameter('lesson', $lesson)
            ->setParameter('status', ResourceStatus::READY)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
