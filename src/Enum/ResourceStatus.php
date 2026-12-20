<?php

declare(strict_types=1);

namespace App\Enum;

enum ResourceStatus: string
{
    case UPLOADING = 'UPLOADING';
    case PROCESSING = 'PROCESSING';
    case READY = 'READY';
    case FAILED = 'FAILED';
    case QUARANTINED = 'QUARANTINED';

    public function label(): string
    {
        return match ($this) {
            self::UPLOADING => 'Uploading',
            self::PROCESSING => 'Processing',
            self::READY => 'Ready',
            self::FAILED => 'Failed',
            self::QUARANTINED => 'Quarantined',
        };
    }
}
