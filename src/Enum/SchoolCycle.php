<?php

namespace App\Enum;

enum SchoolCycle: string
{
    case PRIMARY = 'PRIMARY';
    case PREPARATORY = 'PREPARATORY';
    case SECONDARY = 'SECONDARY';

    public function label(): string
    {
        return match ($this) {
            self::PRIMARY => 'Primary',
            self::PREPARATORY => 'Middle school',
            self::SECONDARY => 'Secondary',
        };
    }

    /**
     * Cycles active in the MAAK catalogue (Grades 1-9).
     *
     * @return list<self>
     */
    public static function activeCases(): array
    {
        return [self::PRIMARY, self::PREPARATORY];
    }
}
