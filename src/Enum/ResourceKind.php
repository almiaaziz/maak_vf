<?php

declare(strict_types=1);

namespace App\Enum;

enum ResourceKind: string
{
    case VIDEO = 'VIDEO';
    case PDF = 'PDF';
    case DOCUMENT = 'DOCUMENT';
    case IMAGE = 'IMAGE';
    case CAPTION = 'CAPTION';

    public function label(): string
    {
        return match ($this) {
            self::VIDEO => 'Video',
            self::PDF => 'PDF',
            self::DOCUMENT => 'Document',
            self::IMAGE => 'Image',
            self::CAPTION => 'Caption',
        };
    }
}
