<?php

namespace App\Enums;

enum InventoryStatus: string
{
    case Counting = 'counting';
    case Review = 'review';
    case Validated = 'validated';

    public function label(): string
    {
        return match ($this) {
            self::Counting => 'En cours de comptage',
            self::Review => 'À valider',
            self::Validated => 'Validé',
        };
    }
}