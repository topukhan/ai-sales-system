<?php

declare(strict_types=1);

namespace App\Domain\Ai\Enums;

enum ToolRisk: string
{
    case Read = 'read';
    case Draft = 'draft';
    case Commit = 'commit';
}
