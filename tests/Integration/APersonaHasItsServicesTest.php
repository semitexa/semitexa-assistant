<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\MadeByContainer;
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

    #[Test]
    public function the_personas_of_the_framework_are_found_through_the_container_too(): void
    {
        self::assertSame((new PersonaRegistry())->framing('framework'), PersonaRegistry::inContainer(new SemitexaContainer())->framing('framework'));
        self::assertNotSame('', PersonaRegistry::inContainer(new SemitexaContainer())->framing('framework'));
    }

    private function discovery(): ClassDiscovery
    {
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttributeInstanceof')->willReturn([PersonaOfTheShop::class]);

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
