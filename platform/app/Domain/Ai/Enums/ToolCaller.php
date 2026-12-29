<?php

declare(strict_types=1);

namespace App\Domain\Ai\Enums;

enum ToolCaller: string
{
    case Ai = 'ai';
    case Person = 'person';
    case Schedule = 'schedule';
}
