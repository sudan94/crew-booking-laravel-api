<?php

declare(strict_types=1);

namespace App\Enums;

enum ResourceType: string
{
    case PERSON = 'person';
    case EQUIPMENT = 'equipment';
    case ROOM = 'room';
}
