<?php

namespace App\Enums;

/** The two times of day, in Eastern Time, when a specialist can take calls. */
enum CallSlot: string
{
    case Morning = 'morning';
    case Afternoon = 'afternoon';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function hours(): string
    {
        return match ($this) {
            self::Morning => '8:00–10:30 AM ET',
            self::Afternoon => '12:30–4:30 PM ET',
        };
    }
}
