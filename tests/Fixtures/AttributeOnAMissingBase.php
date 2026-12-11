<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Fixtures;

/**
 * An attribute whose class cannot load: its parent does not exist. Autoloading
 * it throws, which an IS_INSTANCEOF attribute lookup does on every attribute
 * of the class it reads.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
// @phpstan-ignore class.notFound (missing on purpose)
final class AttributeOnAMissingBase extends \Semitexa\Assistant\Tests\Fixtures\NoSuchBaseAttribute
{
}
