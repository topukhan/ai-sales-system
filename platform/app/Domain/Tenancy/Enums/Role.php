<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Enums;

enum Role: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Staff = 'staff';
}
