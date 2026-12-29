<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Assistant\Application\Console\Command\AiAssistantCommand;
use Semitexa\Assistant\Application\Service\SkillExecutor;
use Semitexa\Assistant\Application\Service\SkillRegistry;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Symfony\Component\Console\Application;

/**
 * tk-assistant-console-skill-lacks-its-services: `ai` built a skill class bare, so one with an injected service worked
 * on the desktop and failed in the terminal at the first use of it.
 */
final class AConsoleSkillHasItsServicesTest extends TestCase
{
    #[Test]
    public function the_terminal_runs_a_skill_that_needs_a_service(): void
    {
        $container = new SemitexaContainer();
        $container->set(ConsoleSkillShelf::class, new ConsoleSkillShelf('three books'));
        $container->set(ContainerInterface::class, $container);

        $command = new AiAssistantCommand();
        $command->setApplication(new Application());
        // As the console does it with every command.
        (new \ReflectionProperty($command, 'container'))->setValue($command, $container->get(ContainerInterface::class));
        $executor = (new \ReflectionMethod($command, 'executor'))->invoke($command);
        self::assertInstanceOf(SkillExecutor::class, $executor);

        $manifest = (new SkillRegistry())->buildManifestFromClasses([ConsoleSkillListsTheShelf::class])->forChannels(['console']);
        $result = $executor->execute('console-skill-lists-the-shelf', [], $manifest);

        self::assertSame([null, 0, 'three books on console'], [$result->error, $result->exitCode, $result->output]);
    }
}

final class ConsoleSkillShelf
{
    public function __construct(public readonly string $holds) {}
}

#[AsTool(
    name: 'console-skill-lists-the-shelf',
    title: 'The shelf',
    useWhen: 'Asked what the shelf holds.',
    destructive: false,
    idempotent: true,
    openWorld: false,
    surfaces: ['console'],
)]
final class ConsoleSkillListsTheShelf implements ToolInterface
{
    #[InjectAsReadonly]
    protected ConsoleSkillShelf $shelf;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->shelf->holds . ' on ' . $call->surface);
    }
}
