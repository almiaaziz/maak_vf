<?php

namespace App\Repository;

use App\Entity\Course;
use App\Entity\Enrollment;
use App\Entity\Review;
use App\Entity\TeacherProfile;
use App\Enum\CourseStatus;
use App\Enum\ReviewStatus;
use App\Enum\VerificationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Course>
 */
class CourseRepository extends ServiceEntityRepository
{
    public const SORTS = ['popular', 'rating', 'price_asc', 'price_desc', 'newest'];

    // Highest value that fits in the INT price column (used for "50+ DT").
    private const PRICE_CEILING = 2000000000;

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
            ->addSelect('t', 's', 'l')
            ->innerJoin('c.teacher', 't')
            ->leftJoin('c.subject', 's')
            ->leftJoin('c.levels', 'l')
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
     * Catalogue search: published courses of verified teachers, with filters and sorting.
     *
     * @param list<int> $levelIds any of these school levels matches
     * @param ?string   $priceFilter free | under20 | 20to50 | over50
     *
     * @return list<Course>
     */
    public function searchPublished(
        ?string $query = null,
        ?int $subjectId = null,
        array $levelIds = [],
        ?string $language = null,
        ?string $priceFilter = null,
        string $sort = 'popular',
    ): array {
        $qb = $this->createQueryBuilder('c')
            ->addSelect('t', 's', 'l')
            ->innerJoin('c.teacher', 't')
            ->leftJoin('c.subject', 's')
            ->leftJoin('c.levels', 'l')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->andWhere('t.verificationStatus = :verification')
            ->setParameter('status', CourseStatus::PUBLISHED)
            ->setParameter('verification', VerificationStatus::VERIFIED->value);

        $term = trim((string) $query);
        if ($term !== '') {
            $qb->andWhere($qb->expr()->orX(
                'LOWER(c.title) LIKE :q',
                'LOWER(c.shortDescription) LIKE :q',
                'LOWER(c.description) LIKE :q',
                'LOWER(c.language) LIKE :q',
                'LOWER(s.name) LIKE :q',
                'LOWER(t.firstName) LIKE :q',
                'LOWER(t.lastName) LIKE :q',
                'LOWER(t.fieldOfStudy) LIKE :q',
            ))->setParameter('q', '%'.addcslashes(mb_strtolower($term), '%_\\').'%');
        }

        if ($subjectId !== null) {
            $qb->andWhere('c.subject = :subject')->setParameter('subject', $subjectId);
        }

        if ($levelIds !== []) {
            // Sub-select so that the joined "l" still lists ALL levels of each course.
            $qb->andWhere('EXISTS (
                SELECT lv.id FROM '.Course::class.' c2 JOIN c2.levels lv
                WHERE c2.id = c.id AND lv.id IN (:levels)
            )')->setParameter('levels', $levelIds);
        }

        if ($language !== null && $language !== '') {
            $qb->andWhere('c.language = :language')->setParameter('language', $language);
        }

        // Price in major units: TND has 1000 minor units, other currencies have 100.
        $bounds = match ($priceFilter) {
            'free' => [0, 0],
            'under20' => [0, 20],
            '20to50' => [20, 50],
            'over50' => [50, null],
            default => null,
        };
        if ($bounds !== null) {
            [$minMajor, $maxMajor] = $bounds;
            $qb->andWhere('(
                    (c.currency = :tnd AND c.priceMinor >= :minTnd AND c.priceMinor <= :maxTnd)
                    OR (c.currency <> :tnd AND c.priceMinor >= :minOther AND c.priceMinor <= :maxOther)
                )')
                ->setParameter('tnd', 'TND')
                ->setParameter('minTnd', $minMajor * 1000)
                ->setParameter('maxTnd', $maxMajor === null ? self::PRICE_CEILING : $maxMajor * 1000)
                ->setParameter('minOther', $minMajor * 100)
                ->setParameter('maxOther', $maxMajor === null ? self::PRICE_CEILING : $maxMajor * 100);
        }

        switch ($sort) {
            case 'price_asc':
                $qb->orderBy('c.priceMinor', 'ASC');
                break;
            case 'price_desc':
                $qb->orderBy('c.priceMinor', 'DESC');
                break;
            case 'newest':
                $qb->orderBy('c.publishedAt', 'DESC');
                break;
            case 'rating':
                $qb->addSelect('(SELECT COALESCE(AVG(r.rating), 0) FROM '.Review::class.' r
                        WHERE r.course = c AND r.status = :approved) AS HIDDEN avgRating')
                    ->setParameter('approved', ReviewStatus::APPROVED)
                    ->orderBy('avgRating', 'DESC');
                break;
            default:
                $qb->addSelect('(SELECT COUNT(e.id) FROM '.Enrollment::class.' e WHERE e.course = c) AS HIDDEN popularity')
                    ->orderBy('popularity', 'DESC');
        }

        return $qb->addOrderBy('c.id', 'DESC')->getQuery()->getResult();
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
            ->addSelect('s', 'l')
            ->innerJoin('c.teacher', 't')
            ->leftJoin('c.subject', 's')
            ->leftJoin('c.levels', 'l')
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
            ->addSelect('t', 's', 'l')
            ->innerJoin('c.teacher', 't')
            ->leftJoin('c.subject', 's')
            ->leftJoin('c.levels', 'l')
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

    public function countPendingReview(): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('status', CourseStatus::PENDING_REVIEW)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<Course>
     */
    public function findPendingModeration(): array
    {
        return $this->createQueryBuilder('c')
            ->addSelect('t', 's', 'l')
            ->innerJoin('c.teacher', 't')
            ->leftJoin('c.subject', 's')
            ->leftJoin('c.levels', 'l')
            ->andWhere('c.status = :status')
            ->andWhere('c.deletedAt IS NULL')
            ->setParameter('status', CourseStatus::PENDING_REVIEW)
            ->orderBy('c.submittedAt', 'ASC')
            ->addOrderBy('c.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Course>
     */
    public function findForAdminModeration(?CourseStatus $status = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->addSelect('t', 's', 'l')
            ->innerJoin('c.teacher', 't')
            ->leftJoin('c.subject', 's')
            ->leftJoin('c.levels', 'l')
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.createdAt', 'DESC');

        if ($status !== null) {
            $qb->andWhere('c.status = :status')
                ->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }
}