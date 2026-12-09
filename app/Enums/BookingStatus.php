<?php

declare(strict_types=1);

namespace App\Enums;

enum BookingStatus: string
{
    case Tentative = 'tentative';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
}
