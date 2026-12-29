<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Enums;

enum HandlingMode: string
{
    case Ai = 'ai';
    case Human = 'human';
}
