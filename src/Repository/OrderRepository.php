<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\Order;
use App\Entity\ParentProfile;
use App\Enum\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Order>
 */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function findPendingForCourse(ParentProfile $parent, Course $course): ?Order
    {
        return $this->createQueryBuilder('o')
            ->join('o.items', 'i')
            ->andWhere('o.parent = :parent')
            ->andWhere('i.course = :course')
            ->andWhere('o.status = :status')
            ->setParameter('parent', $parent)
            ->setParameter('course', $course)
            ->setParameter('status', OrderStatus::PENDING)
            ->orderBy('o.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<Order>
     */
    public function findForParent(ParentProfile $parent): array
    {
        return $this->createQueryBuilder('o')
            ->addSelect('i')
            ->leftJoin('o.items', 'i')
            ->andWhere('o.parent = :parent')
            ->setParameter('parent', $parent)
            ->orderBy('o.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Order>
     */
    public function findForAdmin(?OrderStatus $status = null): array
    {
        $qb = $this->createQueryBuilder('o')
            ->addSelect('p', 'i')
            ->join('o.parent', 'p')
            ->leftJoin('o.items', 'i')
            ->orderBy('o.createdAt', 'DESC');

        if ($status !== null) {
            $qb->andWhere('o.status = :status')->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }
    
    public function findLatestForCourseWithStatus(ParentProfile $parent, Course $course, OrderStatus $status): ?Order
    {
        return $this->createQueryBuilder('o')
            ->join('o.items', 'i')
            ->andWhere('o.parent = :parent')
            ->andWhere('i.course = :course')
            ->andWhere('o.status = :status')
            ->setParameter('parent', $parent)
            ->setParameter('course', $course)
            ->setParameter('status', $status)
            ->orderBy('o.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}