<?php

declare(strict_types=1);

namespace App\Enums;

enum ResourceType: string
{
    case Person = 'person';
    case Equipment = 'equipment';
    case Room = 'room';
}
