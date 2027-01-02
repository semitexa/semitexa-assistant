<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Application\Service;

use Psr\Container\ContainerInterface;
use ReflectionClass;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Assistant\Attribute\AsAiPersona;
use Semitexa\Assistant\Domain\Contract\AiPersonaInterface;

/**
 * Discovers {@see AsAiPersona}-marked personas and resolves the right one for a
 * situation, so initialization is flexible: the OS shell asks for the `os`
 * persona, the console asks for `framework`, and new contexts can be added by
 * simply declaring a new persona class — no changes to the planner.
 */
final class PersonaRegistry
{
    /** @var array<string, class-string<AiPersonaInterface>> */
    private array $byContext = [];

    /** @var array<class-string, AiPersonaInterface> */
    private array $made = [];

    private ?string $defaultContext = null;

    private bool $built = false;

    /** @param (\Closure(class-string): object)|null $make makes a persona of its class; none: `new $class()` */
    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
        private readonly ?\Closure $make = null,
    ) {}

    /**
     * Personas with their #[InjectAsReadonly] services, so what a project puts in place of one of those (its own
     * guidance for prompts, say) reaches the model. Made bare, a persona has the framework's own.
     *
     * A persona is made when its situation is asked for, once for this registry: it keeps nothing of a request.
     */
    public static function inContainer(ContainerInterface $container): self
    {
        return new self(make: MadeByContainer::of($container));
    }

    /**
     * The persona for a situation, falling back to the default persona, then
     * null when none is registered at all.
     */
    public function resolve(?string $context): ?AiPersonaInterface
    {
        $this->build();

        $class = $this->byContext[$context ?? ''] ?? $this->byContext[$this->defaultContext ?? ''] ?? null;
        if ($class === null) {
            return null;
        }

        return $this->made[$class] ??= $this->make($class);
    }

    /**
     * Convenience: the framing string for a situation, or '' when no persona
     * resolves (the planner then applies its own generic fallback).
     */
    public function framing(?string $context): string
    {
        return $this->resolve($context)?->systemFraming() ?? '';
    }

    /** @param class-string<AiPersonaInterface> $class */
    private function make(string $class): AiPersonaInterface
    {
        $persona = $this->make !== null ? ($this->make)($class) : new $class();
        assert($persona instanceof AiPersonaInterface);

        return $persona;
    }

    private function build(): void
    {
        if ($this->built) {
            return;
        }

        foreach ($this->classDiscovery()->findClassesWithAttributeInstanceof(AsAiPersona::class) as $class) {
            if (!class_exists($class) || !is_subclass_of($class, AiPersonaInterface::class)) {
                continue;
            }
            $ref = new ReflectionClass($class);
            $attributes = $ref->getAttributes(AsAiPersona::class, \ReflectionAttribute::IS_INSTANCEOF);
            if ($attributes === []) {
                continue;
            }
            $meta = $attributes[0]->newInstance();
            $this->byContext[$meta->context] = $class;
            if ($meta->isDefault) {
                $this->defaultContext = $meta->context;
            }
        }

        // Flag LAST: findClassesWithAttribute() autoloads (file IO — a coroutine
        // suspension point under SWOOLE_HOOK_ALL), so flag-first would let a
        // concurrent caller on a SHARED instance observe an empty registry and
        // silently resolve no persona. Instances are per-use today, but this
        // class reads like a service — same lesson as OrmManager::getMapperRegistry.
        $this->built = true;
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ??= new ClassDiscovery();
    }
}
