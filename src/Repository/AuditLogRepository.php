<?php

namespace App\Repository;

use App\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AuditLog>
 */
class AuditLogRepository extends ServiceEntityRepository
{
    public const DEFAULT_PER_PAGE = 15;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * @return array{
     *     items: list<AuditLog>,
     *     totalItems: int,
     *     totalPages: int,
     *     currentPage: int,
     *     perPage: int,
     * }
     */
    public function paginateFiltered(
        ?string $action = null,
        ?string $entityType = null,
        ?string $query = null,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
    ): array {
        $qb = $this->createQueryBuilder('l')
            ->leftJoin('l.actor', 'a')
            ->addSelect('a')
            ->orderBy('l.createdAt', 'DESC')
            ->addOrderBy('l.id', 'DESC');

        if ($action !== null && $action !== '') {
            $qb->andWhere('l.action = :action')
                ->setParameter('action', strtoupper(trim($action)));
        }

        if ($entityType !== null && $entityType !== '') {
            $qb->andWhere('l.entityType = :entityType')
                ->setParameter('entityType', trim($entityType));
        }

        $cleanQuery = trim((string) $query);
        if ($cleanQuery !== '') {
            $qb->andWhere(
                $qb->expr()->orX(
                    'LOWER(a.email) LIKE :q',
                    'LOWER(l.action) LIKE :q',
                    'LOWER(l.entityType) LIKE :q',
                    'LOWER(l.entityId) LIKE :q',
                    'LOWER(l.ip) LIKE :q',
                )
            )->setParameter('q', '%'.mb_strtolower($cleanQuery).'%');
        }

        $countQb = clone $qb;
        $totalItems = (int) $countQb
            ->select('COUNT(l.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();

        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $currentPage = max(1, min($page, $totalPages));

        $qb->setFirstResult(($currentPage - 1) * $perPage)
            ->setMaxResults($perPage);

        $paginator = new Paginator($qb->getQuery(), fetchJoinCollection: false);
        /** @var list<AuditLog> $items */
        $items = iterator_to_array($paginator, false);

        return [
            'items' => $items,
            'totalItems' => $totalItems,
            'totalPages' => $totalPages,
            'currentPage' => $currentPage,
            'perPage' => $perPage,
        ];
    }

    /**
     * @return list<string>
     */
    public function findDistinctActions(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('DISTINCT l.action AS action')
            ->orderBy('l.action', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_values(array_filter(array_map(
            static fn (array $row): string => (string) ($row['action'] ?? ''),
            $rows,
        )));
    }

    /**
     * @return list<string>
     */
    public function findDistinctEntityTypes(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('DISTINCT l.entityType AS entityType')
            ->orderBy('l.entityType', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_values(array_filter(array_map(
            static fn (array $row): string => (string) ($row['entityType'] ?? ''),
            $rows,
        )));
    }
}
