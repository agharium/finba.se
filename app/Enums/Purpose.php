<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum Purpose: string implements HasLabel
{
    case TITHE = 'TITHE';
    case OFFERING = 'OFFERING';
    case FIRSTFRUITS = 'FIRSTFRUITS';

    public static function categoryOptions(): array
    {
        return [
            self::TITHE->value => self::TITHE->getLabel(),
            self::OFFERING->value => self::OFFERING->getLabel(),
        ];
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::TITHE => __('contributions.tithe'),
            self::OFFERING => __('contributions.offering'),
            self::FIRSTFRUITS => __('contributions.firstfruits'),
        };
    }
}
