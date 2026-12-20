<?php

namespace App\Service;

use App\Entity\Setting;
use App\Entity\User;
use App\Repository\SettingRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Manages persisted platform key/value settings with audit logging.
 */
final readonly class AdminSettingsService
{
    private const KNOWN_DESCRIPTIONS = [
        'platform_name' => 'Public marketplace brand name',
        'support_email' => 'Contact address shown in footer and emails',
        'default_currency' => 'Default currency for course pricing and orders',
        'max_students_per_parent' => 'Maximum active child profiles per parent account',
        'commission_rate_percent' => 'Platform fee percentage applied to course sales',
        'maintenance_mode' => 'Set to true to pause public marketplace access',
    ];

    private const DEFAULT_SETTINGS = [
        'platform_name' => 'MAAK',
        'support_email' => 'hello@maak.tn',
        'default_currency' => 'TND',
        'max_students_per_parent' => '3',
        'commission_rate_percent' => '15',
        'maintenance_mode' => 'false',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingRepository $settings,
        private AuditLogger $auditLogger,
    ) {}

    /**
     * @return list<array{
     *     id: ?int,
     *     key: string,
     *     value: string,
     *     description: string,
     *     updatedAt: ?\DateTimeImmutable,
     * }>
     */
    public function listAll(): array
    {
        $existing = $this->settings->findAllOrdered();
        if ($existing === []) {
            $this->seedDefaults();
            $existing = $this->settings->findAllOrdered();
        }

        return array_map(
            static fn (Setting $setting): array => [
                'id' => $setting->getId(),
                'key' => $setting->getKey(),
                'value' => $setting->getValue(),
                'description' => self::KNOWN_DESCRIPTIONS[$setting->getKey()] ?? 'Custom platform setting',
                'updatedAt' => $setting->getUpdatedAt(),
            ],
            $existing,
        );
    }

    /**
     * @param array<string, mixed> $submittedValues
     */
    public function saveSubmitted(
        array $submittedValues,
        string $newKey,
        string $newValue,
        User $admin,
    ): int {
        $now = new \DateTimeImmutable();
        $changesCount = 0;

        foreach ($this->settings->findAllOrdered() as $setting) {
            $key = $setting->getKey();
            if (!array_key_exists($key, $submittedValues) || !is_string($submittedValues[$key])) {
                continue;
            }

            $cleanValue = trim($submittedValues[$key]);
            if ($cleanValue === '') {
                throw new \InvalidArgumentException(sprintf('Value for "%s" cannot be empty.', $key));
            }
            if (mb_strlen($cleanValue) > 255) {
                throw new \InvalidArgumentException(sprintf('Value for "%s" must be 255 characters or fewer.', $key));
            }

            $oldValue = $setting->getValue();
            if ($oldValue !== $cleanValue) {
                $setting->updateValue($cleanValue, $admin->getId(), $now);
                $this->auditLogger->log(
                    action: 'SETTING_UPDATED',
                    entityType: 'Setting',
                    entityId: $key,
                    before: ['value' => $oldValue],
                    after: ['value' => $cleanValue],
                    actor: $admin,
                    flush: false,
                );
                ++$changesCount;
            }
        }

        $cleanNewKey = trim($newKey);
        $cleanNewValue = trim($newValue);
        if ($cleanNewKey !== '') {
            $normalizedKey = $this->normalizeKey($cleanNewKey);
            if ($cleanNewValue === '') {
                throw new \InvalidArgumentException(sprintf('Enter a value for new setting "%s".', $normalizedKey));
            }
            if (mb_strlen($cleanNewValue) > 255) {
                throw new \InvalidArgumentException('Setting value must be 255 characters or fewer.');
            }

            $existing = $this->settings->findOneByKey($normalizedKey);
            if ($existing instanceof Setting) {
                $oldValue = $existing->getValue();
                if ($oldValue !== $cleanNewValue) {
                    $existing->updateValue($cleanNewValue, $admin->getId(), $now);
                    $this->auditLogger->log(
                        action: 'SETTING_UPDATED',
                        entityType: 'Setting',
                        entityId: $normalizedKey,
                        before: ['value' => $oldValue],
                        after: ['value' => $cleanNewValue],
                        actor: $admin,
                        flush: false,
                    );
                    ++$changesCount;
                }
            } else {
                $setting = (new Setting())
                    ->setKey($normalizedKey)
                    ->updateValue($cleanNewValue, $admin->getId(), $now);
                $this->entityManager->persist($setting);

                $this->auditLogger->log(
                    action: 'SETTING_CREATED',
                    entityType: 'Setting',
                    entityId: $normalizedKey,
                    before: null,
                    after: ['value' => $cleanNewValue],
                    actor: $admin,
                    flush: false,
                );
                ++$changesCount;
            }
        }

        if ($changesCount > 0) {
            $this->entityManager->flush();
        }

        return $changesCount;
    }

    public function seedDefaults(?int $adminUserId = null): void
    {
        $now = new \DateTimeImmutable();
        $added = false;

        foreach (self::DEFAULT_SETTINGS as $key => $value) {
            if ($this->settings->findOneByKey($key) instanceof Setting) {
                continue;
            }

            $setting = (new Setting())
                ->setKey($key)
                ->updateValue($value, $adminUserId, $now);
            $this->entityManager->persist($setting);
            $added = true;
        }

        if ($added) {
            $this->entityManager->flush();
        }
    }

    private function normalizeKey(string $raw): string
    {
        $normalized = preg_replace('/[^a-z0-9_]+/', '_', strtolower(trim($raw))) ?? '';
        $normalized = trim($normalized, '_');

        if ($normalized === '') {
            throw new \InvalidArgumentException('Setting key must contain letters or numbers.');
        }

        return substr($normalized, 0, 120);
    }
}
