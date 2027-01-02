<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Application\Console\Command;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Llm\Application\Service\LlmProviderResolver;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Assistant\Domain\Model\PlannerResponse;
use Semitexa\Assistant\Domain\Enum\PlannerResponseType;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Exception\PolicyViolationException;
use Semitexa\Assistant\Application\Service\SkillExecutor;
use Semitexa\Assistant\Application\Service\PersonaRegistry;
use Semitexa\Assistant\Application\Service\Planner;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Application\Service\SkillRegistry;
use Semitexa\Assistant\Application\Service\ConversationSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ai', description: 'Start an interactive AI assistant backed by a local LLM. Uses tools declared with #[AsTool].')]
final class AiAssistantCommand extends Command
{
    /**
     * What this surface is. The CLI assistant runs on the console, and saying so
     * is what stops it proposing a skill the console cannot run.
     */
    private const CHANNEL = 'console';

    #[InjectAsReadonly]
    protected LlmProviderResolver $providers;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    protected function configure(): void
    {
        $this
            ->setName('ai')
            ->setDescription('Start an interactive AI assistant backed by a local LLM. Uses tools declared with #[AsTool].')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be executed without running anything')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip confirmation prompts and execute all proposed skills automatically');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // ask() answers null at once without a terminal: the conversation loop
        // spun forever on `ai --no-interaction` (review, assistant#1).
        if (!$input->isInteractive()) {
            $io->error('ai is a conversation and needs a terminal; run it without --no-interaction.');

            return Command::FAILURE;
        }
        $provider = $this->providers->provider();
        $dryRun = (bool) $input->getOption('dry-run');
        $autoConfirm = (bool) $input->getOption('yes');

        $io->title('Semitexa AI Assistant');
        $io->text([
            'Provider : ' . $provider->name() . ' @ ' . $provider->baseUrl(),
            'Model    : ' . $provider->model(),
            'Type "exit" or "quit" to end the session. Type "clear" to reset conversation.',
        ]);

        if (!$provider->healthCheck()) {
            $io->error([
                'Cannot reach the LLM provider at ' . $provider->baseUrl(),
                'Ensure Ollama (or your LLM runtime) is running and accessible.',
            ]);
            return Command::FAILURE;
        }

        $io->success('Provider is healthy.');

        $registry = new SkillRegistry();
        // Scoped to the surface this actually is. Unscoped, it planned off every
        // channel and could propose a ui skill that opens a window a terminal
        // has no way to open — which SkillExecutor, defaulting to 'console',
        // then refused. The planner proposing what the executor will not run is
        // what the scoped type exists to make impossible.
        $manifest = $registry->buildManifest()->forChannels([self::CHANNEL]);

        if ($manifest->isEmpty()) {
            $io->warning('No tools are registered. Add #[AsTool] to a command or a ToolInterface class.');
        } else {
            $io->text(sprintf('%d skill(s) available. Run `ai:skills` to see them.', count($manifest->skills())));
        }

        $planner = new Planner();
        // The console operates as the framework assistant (see PersonaRegistry).
        $frameworkPersona = PersonaRegistry::inContainer($this->container)->framing('framework');
        $systemPrompt = $planner->buildSystemPrompt($manifest, $frameworkPersona !== '' ? $frameworkPersona : null);
        $session = new ConversationSession();

        $executor = $this->executor();

        $io->newLine();

        while (true) {
            $userInput = $io->ask('You');

            if (!is_string($userInput) || $userInput === '') {
                continue;
            }

            $normalized = strtolower(trim($userInput));
            if (in_array($normalized, ['exit', 'quit'], true)) {
                $io->text('Goodbye.');
                return Command::SUCCESS;
            }

            if ($normalized === 'clear') {
                $session->clear();
                $io->text('Conversation cleared.');
                continue;
            }

            $session->addUserMessage($userInput);

            $request = new LlmRequest(
                systemPrompt: $systemPrompt,
                userMessage: $userInput,
                history: array_slice($session->getHistory(), 0, -1),
            );

            $io->text('<comment>Thinking...</comment>');

            $llmResponse = $provider->complete($request);
            $plannerResponse = $planner->parseResponse($llmResponse, manifest: $manifest);

            if ($output->isVerbose() && !$llmResponse->success) {
                $io->text(sprintf('<fg=yellow>[debug] LLM error: %s</>', $llmResponse->error ?? 'unknown'));
            }

            if ($output->isVerbose()
                && $llmResponse->success
                && $plannerResponse->jsonExtractionFailed
            ) {
                $io->text(sprintf(
                    '<fg=yellow>[debug] JSON extraction failed, raw: %s</>',
                    mb_substr($llmResponse->content, 0, 200),
                ));
            }

            if ($llmResponse->success && $llmResponse->content !== '') {
                $session->addAssistantMessage($llmResponse->content);
            } else {
                $session->addAssistantMessage('[Assistant unavailable]');
            }

            $this->renderObservabilityLine($io, $llmResponse);

            match ($plannerResponse->type) {
                PlannerResponseType::Answer => $io->text('<info>Assistant:</info> ' . ($plannerResponse->message ?? $plannerResponse->reason)),
                PlannerResponseType::Ask => $io->text('<info>Assistant (needs more info):</info> ' . ($plannerResponse->message ?? '')),
                PlannerResponseType::Refuse => $io->warning('Assistant declined: ' . ($plannerResponse->message ?? $plannerResponse->reason)),
                // A chain of skills is run by the OS desktop's loop; this console
                // runs one at a time and says so, where it used to stop on an
                // UnhandledMatchError.
                PlannerResponseType::ProposePipeline => $io->warning(sprintf(
                    'The assistant proposed %d steps in a row; this console runs one skill at a time. Ask for the first step.',
                    count($plannerResponse->steps),
                )),
                PlannerResponseType::ProposeSkill => $this->handleSkillProposal(
                    io: $io,
                    plannerResponse: $plannerResponse,
                    manifest: $manifest,
                    executor: $executor,
                    dryRun: $dryRun,
                    autoConfirm: $autoConfirm,
                ),
            };

            $io->newLine();
        }
    }

    private function executor(): ?SkillExecutor
    {
        $application = $this->getApplication();

        return $application !== null ? SkillExecutor::inContainer($application, $this->container) : null;
    }

    private function handleSkillProposal(
        SymfonyStyle $io,
        PlannerResponse $plannerResponse,
        ScopedSkillManifest $manifest,
        ?SkillExecutor $executor,
        bool $dryRun,
        bool $autoConfirm,
    ): void {
        $skillName = $plannerResponse->skill;
        if ($skillName === null) {
            $io->warning('Assistant proposed a skill but did not name one.');
            return;
        }

        $entry = $manifest->findSkill($skillName);
        if ($entry === null) {
            $io->error("Assistant proposed unknown skill '{$skillName}'. This proposal was rejected.");
            return;
        }

        $io->section('Proposed Action');
        $io->definitionList(
            ['Skill' => $skillName],
            ['Risk level' => $entry->riskLevel->value],
            ['Reason' => $plannerResponse->reason],
            ['Confidence' => $plannerResponse->confidence !== null ? number_format($plannerResponse->confidence * 100, 0) . '%' : 'N/A'],
        );

        if ($plannerResponse->arguments !== []) {
            $io->text('Arguments:');
            foreach ($plannerResponse->arguments as $k => $v) {
                $io->text(sprintf('  --%s = %s', $k, is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? (string) $v : (string) json_encode($v))));
            }
        }

        if ($dryRun) {
            $io->note('[dry-run] Execution skipped.');
            return;
        }

        if ($executor === null) {
            $io->error('Executor is not available — cannot run skill in this context.');
            return;
        }

        $needsConfirmation = match ($entry->confirmation) {
            AiConfirmationMode::Always => true,
            AiConfirmationMode::WhenMutating => true,
            AiConfirmationMode::Never => false,
        };

        if ($needsConfirmation && !$autoConfirm && !$io->confirm(sprintf('Execute skill "%s"?', $skillName), false)) {
            $io->text('Execution cancelled.');
            return;
        }

        try {
            $result = $executor->execute($skillName, $plannerResponse->arguments, $manifest, self::CHANNEL);
            if ($result->isSuccess()) {
                $io->success('Skill executed successfully (exit code 0).');
            } else {
                $io->warning(sprintf('Skill exited with code %d.', $result->exitCode));
                // The reason a skill failed is in error, not in output (review, assistant#1).
                if ($result->error !== null && $result->error !== '') {
                    $io->text('Error: ' . $result->error);
                }
            }
            if ($result->output !== '') {
                $io->text($result->output);
            }
        } catch (PolicyViolationException $e) {
            $io->error('Policy violation: ' . $e->getMessage());
        }
    }

    private function renderObservabilityLine(SymfonyStyle $io, LlmResponse $llmResponse): void
    {
        $parts = [];
        if ($llmResponse->latencyMs !== null) {
            $parts[] = sprintf('latency=%.0fms', $llmResponse->latencyMs);
        }
        if ($llmResponse->tokensUsed !== null) {
            $parts[] = sprintf('tokens=%d', $llmResponse->tokensUsed);
        }
        if ($parts !== []) {
            $io->text('<fg=gray>[' . implode(' | ', $parts) . ']</>');
        }
    }
}
