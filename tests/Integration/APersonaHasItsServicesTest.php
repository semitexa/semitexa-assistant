<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\MadeByContainer;
use Semitexa\Assistant\Application\Service\Persona\FrameworkPersona;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Assistant\Attribute\AsAiPersona;
use Semitexa\Assistant\Domain\Contract\AiPersonaInterface;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Core\Discovery\ClassDiscovery;

/**
 * tk-persona-from-container: personas were made with `new`, so a service a project put in place of the framework's
 * never reached what the model is told of itself.
 */
final class APersonaHasItsServicesTest extends TestCase
{
    #[Test]
    public function a_persona_made_by_the_container_speaks_with_the_services_of_the_project(): void
    {
        $container = new SemitexaContainer();
        $container->set(PersonaShelf::class, new PersonaShelf('the shop of Anna'));

        self::assertSame('You work for the shop of Anna.', (new PersonaRegistry($this->discovery(), MadeByContainer::of($container)))->framing('shop'));
    }

    #[Test]
    public function without_a_container_it_is_made_bare_as_before(): void
    {
        self::assertSame('You work for nobody.', (new PersonaRegistry($this->discovery()))->framing('shop'));
    }

    /** The empty container can make nothing with a service, and nobody asks it to: only the persona of the situation is made. */
    #[Test]
    public function the_personas_of_the_framework_are_found_through_the_container_too(): void
    {
        self::assertSame('You work for nobody.', $this->bothIn(static fn (string $class): object => $class === PersonaOfTheShop::class ? new $class() : throw new \LogicException($class))->framing('shop'));
        self::assertSame((new PersonaRegistry())->framing('framework'), PersonaRegistry::inContainer(new SemitexaContainer())->framing('framework'));
        self::assertNotSame('', PersonaRegistry::inContainer(new SemitexaContainer())->framing('framework'));
    }

    /** @param \Closure(class-string): object $make */
    private function bothIn(\Closure $make): PersonaRegistry
    {
        return new PersonaRegistry($this->discovery(PersonaOfTheShop::class, FrameworkPersona::class), $make);
    }

    /** @param class-string ...$personas */
    private function discovery(string ...$personas): ClassDiscovery
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttributeInstanceof')->willReturn($personas ?: [PersonaOfTheShop::class]);

        return $discovery;
    }
}

final class PersonaShelf
{
    public function __construct(public readonly string $owner) {}
}

#[AsAiPersona(context: 'shop')]
final class PersonaOfTheShop implements AiPersonaInterface
{
    #[InjectAsReadonly]
    protected PersonaShelf $shelf;

    public function contextName(): string
    {
        return 'shop';
    }

    public function systemFraming(): string
    {
        return 'You work for ' . (isset($this->shelf) ? $this->shelf->owner : 'nobody') . '.';
    }
}
