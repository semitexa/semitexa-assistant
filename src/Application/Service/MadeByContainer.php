<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Application\Service;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Container\SemitexaContainer;

/** How a discovered class (a skill, a persona) is made so that it gets its #[InjectAsReadonly] services. */
final class MadeByContainer
{
    /** @return \Closure(class-string): object */
    public static function of(ContainerInterface $container): \Closure
    {
        return static function (string $class) use ($container): object {
            // Both live on the concrete container; the bound type is the PSR interface.
            if (!$container instanceof SemitexaContainer) {
                return new $class();
            }
            $made = $container->resolve($class);
            $container->injectInto($made);

            return $made;
        };
    }
}
