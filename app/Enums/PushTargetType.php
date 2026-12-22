<?php

namespace App\Enums;

enum PushTargetType: string
{
    case ALL_USERS = 'all_users';
    case TOPIC = 'topic';
    case USERS = 'users';

    public function label(): string
    {
        return match ($this) {
            self::ALL_USERS => 'All Users (topic)',
            self::TOPIC => 'Custom Topic',
            self::USERS => 'Specific User(s)',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
