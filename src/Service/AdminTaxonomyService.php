<?php

namespace App\Service;

use App\Entity\SchoolLevel;
use App\Entity\Subject;
use App\Enum\SchoolCycle;
use App\Repository\SchoolLevelRepository;
use App\Repository\SubjectRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Manages Subject and SchoolLevel catalogue taxonomy with consecutive ordering.
 */
final readonly class AdminTaxonomyService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SubjectRepository $subjects,
        private SchoolLevelRepository $schoolLevels,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * @return list<Subject>
     */
    public function listSubjects(): array
    {
        return $this->subjects->findAllOrdered();
    }

    public function addSubject(string $name): Subject
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new \InvalidArgumentException('Subject name is required.');
        }

        if (mb_strlen($cleanName) > 255) {
            throw new \InvalidArgumentException('Subject name must be 255 characters or fewer.');
        }

        $this->assertUniqueSubjectName($cleanName);

        $subject = (new Subject())
            ->setName($cleanName)
            ->setPosition($this->subjects->getNextPosition())
            ->setIsActive(true);

        $this->entityManager->persist($subject);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'SUBJECT_CREATED',
            entityType: 'Subject',
            entityId: $subject->getId(),
            before: null,
            after: ['name' => $subject->getName(), 'position' => $subject->getPosition(), 'isActive' => $subject->isActive()],
        );

        return $subject;
    }

    public function updateSubject(Subject $subject, string $name): void
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new \InvalidArgumentException('Subject name is required.');
        }

        if (mb_strlen($cleanName) > 255) {
            throw new \InvalidArgumentException('Subject name must be 255 characters or fewer.');
        }

        $this->assertUniqueSubjectName($cleanName, $subject->getId());

        $oldName = $subject->getName();
        $subject->setName($cleanName);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'SUBJECT_UPDATED',
            entityType: 'Subject',
            entityId: $subject->getId(),
            before: ['name' => $oldName],
            after: ['name' => $subject->getName()],
        );
    }

    public function toggleSubject(Subject $subject): Subject
    {
        $wasActive = $subject->isActive();
        if ($wasActive) {
            $subject->deactivate();
        } else {
            $subject->activate();
        }

        $this->entityManager->flush();

        $this->auditLogger->log(
            action: $subject->isActive() ? 'SUBJECT_ACTIVATED' : 'SUBJECT_DEACTIVATED',
            entityType: 'Subject',
            entityId: $subject->getId(),
            before: ['isActive' => $wasActive],
            after: ['isActive' => $subject->isActive(), 'name' => $subject->getName()],
        );

        return $subject;
    }

    public function moveSubject(Subject $subject, string $direction): void
    {
        $oldPosition = $subject->getPosition();
        $items = $this->subjects->findAllOrdered();
        $this->reorderItems($items, $subject->getId(), $direction);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'SUBJECT_REORDERED',
            entityType: 'Subject',
            entityId: $subject->getId(),
            before: ['position' => $oldPosition],
            after: ['position' => $subject->getPosition(), 'direction' => $direction, 'name' => $subject->getName()],
        );
    }

    /**
     * @return list<SchoolLevel>
     */
    public function listSchoolLevels(): array
    {
        return $this->schoolLevels->findAllOrdered();
    }

    public function addSchoolLevel(string $name, string $code, string $cycleValue): SchoolLevel
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new \InvalidArgumentException('School level name is required.');
        }

        if (mb_strlen($cleanName) > 255) {
            throw new \InvalidArgumentException('School level name must be 255 characters or fewer.');
        }

        $cycle = $this->parseSupportedCycle($cycleValue);
        $cleanCode = $this->normalizeCode($code !== '' ? $code : $cleanName);
        $this->assertUniqueLevelCode($cleanCode);

        $level = (new SchoolLevel())
            ->setName($cleanName)
            ->setCode($cleanCode)
            ->setCycle($cycle)
            ->setPosition($this->schoolLevels->getNextPosition())
            ->setIsActive(true);

        $this->entityManager->persist($level);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'SCHOOL_LEVEL_CREATED',
            entityType: 'SchoolLevel',
            entityId: $level->getId(),
            before: null,
            after: [
                'name' => $level->getName(),
                'code' => $level->getCode(),
                'cycle' => $level->getCycle()->value,
                'position' => $level->getPosition(),
            ],
        );

        return $level;
    }

    public function updateSchoolLevel(SchoolLevel $level, string $name, string $code, string $cycleValue): void
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new \InvalidArgumentException('School level name is required.');
        }

        if (mb_strlen($cleanName) > 255) {
            throw new \InvalidArgumentException('School level name must be 255 characters or fewer.');
        }

        $cycle = $this->parseSupportedCycle($cycleValue);
        $cleanCode = $code !== '' ? $this->normalizeCode($code) : (string) $level->getCode();
        $this->assertUniqueLevelCode($cleanCode, $level->getId());

        $before = [
            'name' => $level->getName(),
            'code' => $level->getCode(),
            'cycle' => $level->getCycle()->value,
        ];

        $level
            ->setName($cleanName)
            ->setCode($cleanCode)
            ->setCycle($cycle);

        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'SCHOOL_LEVEL_UPDATED',
            entityType: 'SchoolLevel',
            entityId: $level->getId(),
            before: $before,
            after: [
                'name' => $level->getName(),
                'code' => $level->getCode(),
                'cycle' => $level->getCycle()->value,
            ],
        );
    }

    public function toggleSchoolLevel(SchoolLevel $level): SchoolLevel
    {
        $wasActive = $level->isActive();
        if ($wasActive) {
            $level->deactivate();
        } else {
            $level->activate();
        }

        $this->entityManager->flush();

        $this->auditLogger->log(
            action: $level->isActive() ? 'SCHOOL_LEVEL_ACTIVATED' : 'SCHOOL_LEVEL_DEACTIVATED',
            entityType: 'SchoolLevel',
            entityId: $level->getId(),
            before: ['isActive' => $wasActive],
            after: ['isActive' => $level->isActive(), 'code' => $level->getCode()],
        );

        return $level;
    }

    public function moveSchoolLevel(SchoolLevel $level, string $direction): void
    {
        $oldPosition = $level->getPosition();
        $items = $this->schoolLevels->findAllOrdered();
        $this->reorderItems($items, $level->getId(), $direction);
        $this->entityManager->flush();

        $this->auditLogger->log(
            action: 'SCHOOL_LEVEL_REORDERED',
            entityType: 'SchoolLevel',
            entityId: $level->getId(),
            before: ['position' => $oldPosition],
            after: ['position' => $level->getPosition(), 'direction' => $direction, 'code' => $level->getCode()],
        );
    }

    private function parseSupportedCycle(string $cycleValue): SchoolCycle
    {
        $cycle = SchoolCycle::tryFrom(strtoupper(trim($cycleValue)));
        if ($cycle === null || !in_array($cycle, SchoolCycle::activeCases(), true)) {
            throw new \InvalidArgumentException('School cycle must be Primary or Middle school.');
        }

        return $cycle;
    }

    private function normalizeCode(string $raw): string
    {
        $upper = strtoupper(trim($raw));
        $normalized = preg_replace('/[^A-Z0-9]+/', '_', $upper) ?? $upper;
        $normalized = trim($normalized, '_');

        if ($normalized === '') {
            throw new \InvalidArgumentException('School level code must contain letters or numbers.');
        }

        return substr($normalized, 0, 64);
    }

    private function assertUniqueSubjectName(string $name, ?int $excludeId = null): void
    {
        $needle = mb_strtolower($name);
        foreach ($this->subjects->findAllOrdered() as $existing) {
            if ($excludeId !== null && $existing->getId() === $excludeId) {
                continue;
            }
            if (mb_strtolower((string) $existing->getName()) === $needle) {
                throw new \InvalidArgumentException(sprintf('Subject "%s" already exists.', $name));
            }
        }
    }

    private function assertUniqueLevelCode(string $code, ?int $excludeId = null): void
    {
        foreach ($this->schoolLevels->findAllOrdered() as $existing) {
            if ($excludeId !== null && $existing->getId() === $excludeId) {
                continue;
            }
            if (strtoupper((string) $existing->getCode()) === $code) {
                throw new \InvalidArgumentException(sprintf('School level code "%s" already exists.', $code));
            }
        }
    }

    /**
     * @param list<Subject|SchoolLevel> $items
     */
    private function reorderItems(array $items, ?int $targetId, string $direction): void
    {
        if ($targetId === null) {
            return;
        }

        foreach ($items as $index => $item) {
            if ($item->getId() === $targetId) {
                $swapIndex = $direction === 'down' ? $index + 1 : $index - 1;
                if (isset($items[$swapIndex])) {
                    [$items[$index], $items[$swapIndex]] = [$items[$swapIndex], $items[$index]];
                }
                break;
            }
        }

        foreach (array_values($items) as $index => $item) {
            $item->setPosition($index + 1);
        }
    }
}
