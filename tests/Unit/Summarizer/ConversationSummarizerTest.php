<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Unit\Summarizer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\ConversationSummarizer;
use Semitexa\Assistant\Application\Prompt\ConversationSummaryPrompt;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Enum\LlmFailure;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Llm\Domain\Model\LlmResponse;
use Semitexa\Prompt\Application\Service\PromptRegistry;
use Semitexa\Prompt\Application\Service\PromptRenderer;
use Semitexa\Prompt\Domain\Contract\PromptRepositoryInterface;
use Semitexa\Prompt\Domain\Model\PromptTemplate;

final class ConversationSummarizerTest extends TestCase
{
    /**
     * What a summary keeps is told with every later message, for good: "the role of the user is unknown" stood there
     * long after the assistant was told the role (tk-persona-from-container).
     */
    public function testTheModelIsToldToLeaveOutWhatGoesStale(): void
    {
        $provider = new CapturingProvider(new LlmResponse('{"summary":"s","active_intent":""}', true));
        (new ConversationSummarizer(new PromptRenderer(), $this->catalog()))
            ->summarize($provider, 'The role of the user is unknown.', '', [['role' => 'user', 'content' => 'how many apps are there?']]);

        $told = (string) $provider->lastRequest?->systemPrompt;
        self::assertStringContainsString('Leave out which role or rights the user has here, and that these are not known, whoever said it and also where the PRIOR SUMMARY has it', $told);
        self::assertStringContainsString('Leave out what the assistant did not know, could not find or failed to read', $told);
        self::assertStringContainsString('write it as what was read then, never as how things are', $told);
        // An empty summary leaves the earlier one in place, and what is stale with it.
        self::assertStringContainsString('"summary" is never empty.', $told);
        // The form of the answer, which the parser reads.
        self::assertStringContainsString('{"summary":"...","active_intent":"..."}', $told);
    }

    public function testSummarizeSendsTheCatalogSystemPromptToTheProvider(): void
    {
        $provider = new CapturingProvider(new LlmResponse('{"summary":"s","active_intent":"i"}', true));
        $summarizer = new ConversationSummarizer(new PromptRenderer(), $this->catalog());

        $summarizer->summarize($provider, 'prior', 'intent', [
            ['role' => 'user', 'content' => 'hello'],
        ]);

        self::assertNotNull($provider->lastRequest);
        self::assertSame(rtrim((new PromptRegistry())->buildFromClasses([ConversationSummaryPrompt::class])['llm.conversation-summary']->system), $provider->lastRequest->systemPrompt);
        self::assertStringContainsString('NEW TURNS:', $provider->lastRequest->userMessage);
    }

    public function testSummarizeParsesProviderJson(): void
    {
        $provider = new CapturingProvider(new LlmResponse('{"summary":"folded","active_intent":"ship it"}', true));
        $summarizer = new ConversationSummarizer(new PromptRenderer(), $this->catalog());

        $result = $summarizer->summarize($provider, 'prior', 'intent', [
            ['role' => 'user', 'content' => 'do the thing'],
        ]);

        self::assertSame('folded', $result['summary']);
        self::assertSame('ship it', $result['active_intent']);
        self::assertTrue($result['changed']);
    }

    public function testAnEmptyAnswerIsNotReportedAsAbsorbed(): void
    {
        // {} keeps both prior fields; it used to come back changed=true, so the
        // caller would drop turns that were never folded (review, assistant#1).
        $provider = new CapturingProvider(new LlmResponse('{}', true));
        $summarizer = new ConversationSummarizer(new PromptRenderer(), $this->catalog());

        $result = $summarizer->summarize($provider, 'prior', 'intent', [
            ['role' => 'user', 'content' => 'do the thing'],
        ]);

        self::assertNotNull($provider->lastRequest, 'the provider was asked');
        self::assertFalse($result['changed']);
        self::assertSame('prior', $result['summary']);
        self::assertSame('intent', $result['active_intent']);
    }

    public function testEmptyBatchReturnsPriorWithoutCallingProvider(): void
    {
        $provider = new CapturingProvider(new LlmResponse('{}', true));
        $summarizer = new ConversationSummarizer(new PromptRenderer(), $this->catalog());

        $result = $summarizer->summarize($provider, 'prior', 'intent', []);

        self::assertNull($provider->lastRequest);
        self::assertFalse($result['changed']);
        self::assertSame('prior', $result['summary']);
        self::assertSame('', $result['why'], 'nothing failed');
    }

    /** What the person was at stood in every later message as their current focus, for good (tk-assistant-finished-focus-is-kept). */
    #[DataProvider('focuses')]
    public function testAFocusIsLetGoWhenTheModelSaysThereIsNoneAndKeptWhenItSaysNothing(string $answer, string $summary, string $focus): void
    {
        $result = (new ConversationSummarizer(new PromptRenderer(), $this->catalog()))
            ->summarize(new CapturingProvider(new LlmResponse($answer, true)), 'prior', 'order the tickets', [['role' => 'user', 'content' => 'thanks, all done']]);

        self::assertSame(['summary' => $summary, 'active_intent' => $focus, 'changed' => true, 'why' => ''], $result);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function focuses(): iterable
    {
        yield 'over' => ['{"summary":"tickets are ordered","active_intent":""}', 'tickets are ordered', ''];
        yield 'over, in blanks' => ['{"summary":"tickets are ordered","active_intent":"  "}', 'tickets are ordered', ''];
        yield 'another one' => ['{"summary":"tickets are ordered","active_intent":"book a hotel"}', 'tickets are ordered', 'book a hotel'];
        yield 'left out' => ['{"summary":"tickets are ordered"}', 'tickets are ordered', 'order the tickets'];
        yield 'null' => ['{"summary":"tickets are ordered","active_intent":null}', 'tickets are ordered', 'order the tickets'];
        yield 'no text' => ['{"summary":"tickets are ordered","active_intent":["none"]}', 'tickets are ordered', 'order the tickets'];
        yield 'false, which is no text either' => ['{"summary":"tickets are ordered","active_intent":false}', 'tickets are ordered', 'order the tickets'];
        yield 'a summary that is no text' => ['{"summary":true,"active_intent":"book a hotel"}', 'prior', 'book a hotel'];
        yield 'a focus alone' => ['{"active_intent":"book a hotel"}', 'prior', 'book a hotel'];
    }

    /** The log said that a conversation could not be summarised, and not why (tk-assistant-summary-says-why-it-failed). */
    #[DataProvider('failures')]
    public function testASummaryThatCannotBeMadeSaysWhyAndNothingOfWhatWasSaid(LlmResponse $answer, string $why): void
    {
        $result = (new ConversationSummarizer(new PromptRenderer(), $this->catalog()))
            ->summarize(new CapturingProvider($answer), 'prior', 'intent', [['role' => 'user', 'content' => 'my secret plan']]);

        self::assertSame(['summary' => 'prior', 'active_intent' => 'intent', 'changed' => false, 'why' => $why], ['summary' => $result['summary'], 'active_intent' => $result['active_intent'], 'changed' => $result['changed'], 'why' => $result['why']]);
    }

    /** @return iterable<string, array{LlmResponse, string}> */
    public static function failures(): iterable
    {
        yield 'a refused key' => [LlmResponse::failed('The key made-up-key is not valid', LlmFailure::Unauthorized), 'unauthorized'];
        yield 'a failure of no known kind' => [new LlmResponse('', false, 'my secret plan was too much'), 'the provider failed'];
        yield 'an answer that was cut' => [new LlmResponse('{"summary":"my secret pl', true), 'its answer is no JSON, or was cut short'];
        yield 'words of its own' => [new LlmResponse('You told me my secret plan.', true), 'its answer is no JSON, or was cut short'];
        yield 'nothing' => [new LlmResponse('', true), 'its answer is no JSON, or was cut short'];
        yield 'an empty map' => [new LlmResponse('{}', true), 'its answer holds no summary'];
        yield 'blanks' => [new LlmResponse('{"summary":" ","active_intent":""}', true), 'its answer holds no summary'];
        yield 'another map' => [new LlmResponse('{"text":"my secret plan"}', true), 'its answer holds no summary'];
    }

    private function catalog(): PromptRepositoryInterface
    {
        $templates = (new PromptRegistry())->buildFromClasses([ConversationSummaryPrompt::class]);

        return new class($templates) implements PromptRepositoryInterface {
            /** @param array<string, PromptTemplate> $templates */
            public function __construct(private array $templates) {}

            public function get(string $id): PromptTemplate
            {
                return $this->templates[$id];
            }

            public function tryGet(string $id): ?PromptTemplate
            {
                return $this->templates[$id] ?? null;
            }

            public function has(string $id): bool
            {
                return isset($this->templates[$id]);
            }

            public function all(): array
            {
                return array_values($this->templates);
            }
        };
    }
}

final class CapturingProvider implements LlmProviderInterface
{
    public ?LlmRequest $lastRequest = null;

    public function __construct(private LlmResponse $response) {}

    public function name(): string
    {
        return 'capturing';
    }

    public function baseUrl(): string
    {
        return '';
    }

    public function model(): string
    {
        return 'fake';
    }

    public function healthCheck(): bool
    {
        return true;
    }

    public function complete(LlmRequest $request): LlmResponse
    {
        $this->lastRequest = $request;

        return $this->response;
    }
}
