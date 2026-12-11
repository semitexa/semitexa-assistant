<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Domain\Enum;

enum AiArgumentPolicy: string
{
    case None = 'none';
    case Allowlisted = 'allowlisted';
    case All = 'all';
}
