<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Application\Service;

use Semitexa\Assistant\Application\Prompt\ConversationSummaryPrompt;
use Semitexa\Llm\Domain\Contract\LlmProviderInterface;
use Semitexa\Llm\Domain\Model\LlmRequest;
use Semitexa\Prompt\Application\Service\PromptRenderer;
use Semitexa\Prompt\Domain\Contract\PromptRepositoryInterface;

/**
 * Folds an aging batch of conversation turns into a compact rolling summary so a
 * long dialogue stays cheap to replay without losing its thread.
 *
 * The orchestrator keeps only a short window of the most-recent turns verbatim;
 * everything older is compressed here into (a) a running natural-language summary
 * of durable facts / decisions / open tasks, and (b) an explicit `active_intent`
 * line naming what the user is currently trying to accomplish. The intent line is
 * what lets the planner hold focus while the user's request arrives in fragments.
 *
 * Pure and provider-agnostic (mirrors {@see Planner}): the caller passes the
 * provider, so this is trivially unit-testable with a fake. Best-effort by
 * contract — if the model errors or returns unparseable output, the PRIOR summary
 * is returned unchanged rather than dropping context on the floor.
 */
final class ConversationSummarizer
{
    /**
     * Cap the summary LLM call: a summary is background context, not the answer,
     * so it must never dominate latency or token spend. Reasoning trace off for
     * the same reason (we only consume the JSON), where the provider supports it.
     */
    private const SUMMARY_MAX_TOKENS = 400;

    /**
     * The system prompt now lives in the prompt catalog as
     * {@see ConversationSummaryPrompt} (id `llm.conversation-summary`) instead of
     * an inline heredoc. Production resolves it through discovery; the optional
     * $prompts seam lets tests bind an in-memory catalog without a full scan.
     */
    public function __construct(
        private ?PromptRenderer $renderer = null,
        private ?PromptRepositoryInterface $prompts = null,
    ) {}

    /**
     * @param list<array{role: string, content: string}> $agingTurns oldest → newest
     * @return array{summary: string, active_intent: string, changed: bool, why: string}
     *         `changed` is false whenever the PRIOR summary is handed back
     *         unmodified (empty batch or any provider/parse failure) — callers
     *         MUST check it before treating the aging turns as absorbed, or a
     *         transient failure silently drops that slice of the conversation.
     *         `why` is then the reason, for the caller's log: the kind of the
     *         provider's failure, or what is wrong with its answer. Never a word
     *         of the conversation, nor of the provider's own error; '' when
     *         there was nothing to fold.
     */
    public function summarize(
        LlmProviderInterface $provider,
        string $priorSummary,
        string $priorIntent,
        array $agingTurns,
    ): array {
        $prior = ['summary' => $priorSummary, 'active_intent' => $priorIntent, 'changed' => false, 'why' => ''];

        if ($agingTurns === []) {
            return $prior;
        }

        $lines = [];
        foreach ($agingTurns as $turn) {
            $role = $turn['role'] === 'user' ? 'User' : 'Assistant';
            $content = trim($turn['content']);
            if ($content === '') {
                continue;
            }
            $lines[] = $role . ': ' . $content;
        }
        if ($lines === []) {
            return $prior;
        }

        $userMessage = "PRIOR SUMMARY:\n" . ($priorSummary !== '' ? $priorSummary : '(none)')
            . "\n\nPRIOR ACTIVE INTENT:\n" . ($priorIntent !== '' ? $priorIntent : '(none)')
            . "\n\nNEW TURNS:\n" . implode("\n", $lines);

        $response = $provider->complete(new LlmRequest(
            systemPrompt: $this->systemPrompt(),
            userMessage: $userMessage,
            history: [],
        ));

        if (!$response->success) {
            return ['why' => $response->failure->value ?? 'the provider failed'] + $prior;
        }

        $decoded = (new Planner())->extractJson(trim($response->content));
        if (!is_array($decoded)) {
            return ['why' => 'its answer is no JSON, or was cut short'] + $prior;
        }

        $summary = is_scalar($decoded['summary'] ?? null) ? trim((string) $decoded['summary']) : '';
        // Null = left out, or no text: nothing is known of the task then, and the earlier one stays. An empty
        // text is the model's answer that there is none any more (the prompt asks for it), and lets it go.
        $intent = is_scalar($decoded['active_intent'] ?? null) ? trim((string) $decoded['active_intent']) : null;

        // Nothing usable came back ({} or blanks): the batch was not folded,
        // so do not report it absorbed (review, assistant#1).
        if ($summary === '' && ($intent ?? '') === '') {
            return ['why' => 'its answer holds no summary'] + $prior;
        }

        return [
            // An empty summary never erases the earlier one: a conversation always has something to say of it.
            'summary' => $summary !== '' ? $summary : $priorSummary,
            'active_intent' => $intent ?? $priorIntent,
            'changed' => true,
            'why' => '',
        ];
    }

    /** Token budget the caller should cap the summary provider to, if it can. */
    public function maxTokens(): int
    {
        return self::SUMMARY_MAX_TOKENS;
    }

    /**
     * Resolve the summary system prompt from the catalog. Rendering is a no-op
     * substitution here (the prompt has no variables), but routing through the
     * renderer is the canonical consumer path and keeps the text in one
     * addressable place.
     */
    private function systemPrompt(): string
    {
        return ($this->renderer ??= new PromptRenderer())
            ->render(new ConversationSummaryPrompt(), [], $this->prompts)
            ->system;
    }
}
