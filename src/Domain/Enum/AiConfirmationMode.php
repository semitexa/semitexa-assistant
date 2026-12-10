<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Domain\Enum;

enum AiConfirmationMode: string
{
    case Never = 'never';
    case Always = 'always';
    case WhenMutating = 'when_mutating';
}
