<?php

declare(strict_types=1);

namespace App\Enums;

enum BookingStatus: string
{
    case TENTATIVE = 'tentative';
    case CONFIRMED = 'confirmed';
    case CANCELLED = 'cancelled';
}
