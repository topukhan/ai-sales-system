<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Enums;

enum AuthorityMode: string
{
    case Internal = 'internal';
    case ExternalApi = 'external_api';
}
