<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Unit\Planner;

use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\PlannerToolSchema;
use Semitexa\Assistant\Domain\Enum\AiArgumentPolicy;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Enum\AiExecutionKind;
use Semitexa\Assistant\Domain\Enum\AiRiskLevel;
use Semitexa\Assistant\Domain\Enum\PlannerResponseType;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Llm\Application\Service\Http\ToolSchema;

final class PlannerToolSchemaTest extends TestCase
{
    private PlannerToolSchema $schema;
    private ScopedSkillManifest $manifest;

    protected function setUp(): void
    {
        $this->schema = new PlannerToolSchema();
        $this->manifest = (new SkillManifest('test', 'now', [
            // Colon in the name — invalid as a Gemini function name, must sanitize.
            $this->skill('os:design-skin', inputs: [
                'prompt' => ['type' => 'string', 'required' => true, 'description' => 'The mood.'],
            ]),
            // No inputs — must still produce a valid (bare object) parameters schema.
            $this->skill('list-tasks', inputs: []),
        ]))->forChannels(['web']);
    }

    public function test_declarations_sanitize_names_and_append_meta_tools(): void
    {
        $declarations = $this->schema->declarationsFor($this->manifest);
        $names = array_column($declarations, 'name');

        // Colon sanitized to underscore; plain name untouched.
        self::assertContains('os_design-skin', $names);
        self::assertContains('list-tasks', $names);

        // The three meta tools are always present.
        self::assertContains(PlannerToolSchema::FINAL_ANSWER, $names);
        self::assertContains(PlannerToolSchema::ASK_USER, $names);
        self::assertContains(PlannerToolSchema::REFUSE, $names);

        self::assertCount(5, $declarations);
    }

    public function test_input_schema_carries_typed_required_parameter(): void
    {
        $declarations = $this->schema->declarationsFor($this->manifest);
        $designSkin = $this->declarationNamed($declarations, 'os_design-skin');

        self::assertSame('OBJECT', $designSkin['parameters']['type']);
        self::assertSame('STRING', $designSkin['parameters']['properties']['prompt']['type']);
        self::assertSame(['prompt'], $designSkin['parameters']['required']);
    }

    public function test_a_flag_input_is_declared_boolean(): void
    {
        // SkillRegistry writes 'flag' for a boolean input and a console switch
        // (review, assistant#1): it was declared STRING.
        $manifest = (new SkillManifest('test', 'now', [
            $this->skill('cache:clear', inputs: [
                'force' => ['type' => 'flag', 'required' => false, 'description' => 'Skip the check.'],
                'tag' => ['type' => 'string', 'required' => false, 'description' => 'One tag.'],
            ]),
        ]))->forChannels(['web']);

        $declaration = $this->declarationNamed($this->schema->declarationsFor($manifest), 'cache_clear');

        self::assertSame('BOOLEAN', $declaration['parameters']['properties']['force']['type']);
        self::assertSame('STRING', $declaration['parameters']['properties']['tag']['type'], 'a string input stays a string');
    }

    /** A console option that takes many values: the list was declared alone, and Gemini refused every message. */
    public function test_a_list_input_says_what_is_in_it(): void
    {
        $manifest = (new SkillManifest('test', 'now', [
            $this->skill('cache:clear', inputs: ['tag' => ['type' => 'array', 'required' => false, 'description' => 'Tags.']]),
        ]))->forChannels(['web']);

        $parameters = $this->declarationNamed($this->schema->declarationsFor($manifest), 'cache_clear')['parameters'];
        self::assertSame(['tag' => ['type' => 'ARRAY', 'description' => 'Tags.', 'items' => ['type' => 'STRING']]], $parameters['properties'] ?? null);

        // The other drivers get the same, in their dialect.
        $schema = ToolSchema::of(['name' => 'cache_clear', 'description' => '', 'parameters' => $parameters])['schema'];
        self::assertSame(['tag' => ['type' => 'array', 'description' => 'Tags.', 'items' => ['type' => 'string']]], $schema['properties'] ?? null);
    }

    public function test_no_input_skill_gets_a_bare_object_schema(): void
    {
        $declarations = $this->schema->declarationsFor($this->manifest);
        $listTasks = $this->declarationNamed($declarations, 'list-tasks');

        // No empty `properties` map (Gemini rejects it), just a bare object type.
        self::assertSame(['type' => 'OBJECT'], $listTasks['parameters']);
    }

    public function test_maps_sanitized_tool_call_back_to_canonical_skill(): void
    {
        $response = $this->schema->mapToolCall(
            ['name' => 'os_design-skin', 'arguments' => ['prompt' => 'calm ocean']],
            $this->manifest,
        );

        self::assertSame(PlannerResponseType::ProposeSkill, $response->type);
        self::assertSame('os:design-skin', $response->skill); // canonical, not sanitized
        self::assertSame(['prompt' => 'calm ocean'], $response->arguments);
    }

    public function test_meta_tool_calls_map_to_answer_ask_refuse(): void
    {
        $answer = $this->schema->mapToolCall(
            ['name' => PlannerToolSchema::FINAL_ANSWER, 'arguments' => ['message' => 'Done.']],
            $this->manifest,
        );
        self::assertSame(PlannerResponseType::Answer, $answer->type);
        self::assertSame('Done.', $answer->message);

        $ask = $this->schema->mapToolCall(
            ['name' => PlannerToolSchema::ASK_USER, 'arguments' => ['message' => 'Which one?']],
            $this->manifest,
        );
        self::assertSame(PlannerResponseType::Ask, $ask->type);
        self::assertSame('Which one?', $ask->message);

        $refuse = $this->schema->mapToolCall(
            ['name' => PlannerToolSchema::REFUSE, 'arguments' => ['message' => 'No.']],
            $this->manifest,
        );
        self::assertSame(PlannerResponseType::Refuse, $refuse->type);
        self::assertSame('No.', $refuse->message);
    }

    /** Gemini writes the arguments in this order, or else by the alphabet: an answer worded first is not changed by what is named after it. */
    public function test_an_answer_names_what_was_not_read_before_it_is_worded(): void
    {
        $answer = array_column($this->schema->declarationsFor($this->manifest), null, 'name')[PlannerToolSchema::FINAL_ANSWER]['parameters'];
        self::assertSame(['not_read', 'message'], $answer['required'] ?? null);
        self::assertSame(['not_read', 'message'], $answer['propertyOrdering'] ?? null);

        self::assertSame('new orders', $this->said(['not_read' => ' new orders ', 'message' => "I don't know."])->notRead);
        self::assertSame(['type' => 'answer', 'reason' => 'Tool call: final_answer', 'message' => "I don't know.", 'not_read' => 'new orders'], $this->said(['not_read' => 'new orders', 'message' => "I don't know."])->toArray());
        self::assertSame('orders, unpaid invoices', $this->said(['not_read' => ['orders', 'unpaid invoices'], 'message' => "I don't know."])->notRead);
        self::assertSame('чи є нові замовлення', $this->said(['not_read' => '«чи є нові замовлення?»', 'message' => 'Не знаю.'])->notRead);
        self::assertSame('orders (unpaid)', $this->said(['not_read' => 'orders (unpaid)', 'message' => "I don't know."])->notRead);
        foreach ([[], ['not_read' => ''], ['not_read' => ' '], ['not_read' => null], ['not_read' => []], ['not_read' => true], ['not_read' => 'None.'], ['not_read' => 'Нічого']] as $nothing) {
            self::assertNull($this->said($nothing + ['message' => '391'])->notRead);
        }
        self::assertSame(['type' => 'answer', 'reason' => 'Tool call: final_answer', 'message' => '391'], $this->said(['message' => '391'])->toArray());
    }

    /** @param array<string, mixed> $with */
    private function said(array $with): \Semitexa\Assistant\Domain\Model\PlannerResponse
    {
        return $this->schema->mapToolCall(['name' => PlannerToolSchema::FINAL_ANSWER, 'arguments' => $with], $this->manifest);
    }

    public function test_a_numeric_skill_name_maps_back_as_a_string(): void
    {
        // "123" is an int array key; mapToolCall threw a TypeError on it (review, assistant#1).
        $manifest = (new SkillManifest('test', 'now', [$this->skill('123', inputs: [])]))->forChannels(['web']);

        $response = $this->schema->mapToolCall(['name' => '123', 'arguments' => []], $manifest);

        self::assertSame('123', $response->skill);
    }

    public function test_unknown_tool_name_refuses_rather_than_guessing(): void
    {
        $response = $this->schema->mapToolCall(
            ['name' => 'not_a_real_skill', 'arguments' => []],
            $this->manifest,
        );

        self::assertSame(PlannerResponseType::Refuse, $response->type);
    }

    /**
     * Two distinct skill names that collapse to the SAME sanitized string
     * (`os:status` and `os_status` both become `os_status`) must still resolve to
     * two distinct, correctly-routable tools — not silently collapse to one.
     */
    public function test_punctuation_collision_disambiguates_both_skills(): void
    {
        $manifest = (new SkillManifest('test', 'now', [
            $this->skill('os:status', inputs: []),
            $this->skill('os_status', inputs: []),
        ]))->forChannels(['web']);

        $names = array_column($this->schema->declarationsFor($manifest), 'name');
        self::assertContains('os_status', $names);
        self::assertContains('os_status_2', $names);

        $first = $this->schema->mapToolCall(['name' => 'os_status', 'arguments' => []], $manifest);
        self::assertSame('os:status', $first->skill);

        $second = $this->schema->mapToolCall(['name' => 'os_status_2', 'arguments' => []], $manifest);
        self::assertSame('os_status', $second->skill);
    }

    /**
     * Two long skill names that differ only after Gemini's 64-char cap (so their
     * sanitized forms collide on the truncated prefix) must also disambiguate.
     */
    public function test_64_char_prefix_collision_disambiguates_both_skills(): void
    {
        $prefix = str_repeat('a', 64);
        $manifest = (new SkillManifest('test', 'now', [
            $this->skill($prefix . '-first', inputs: []),
            $this->skill($prefix . '-second', inputs: []),
        ]))->forChannels(['web']);

        $names = array_column($this->schema->declarationsFor($manifest), 'name');
        self::assertContains($prefix, $names);
        self::assertContains(substr($prefix, 0, 62) . '_2', $names);

        $second = $this->schema->mapToolCall(
            ['name' => substr($prefix, 0, 62) . '_2', 'arguments' => []],
            $manifest,
        );
        self::assertSame($prefix . '-second', $second->skill);
    }

    /**
     * A skill literally named after a meta tool must never shadow it — the meta
     * tool call always wins, and the skill gets a disambiguated name instead.
     */
    public function test_skill_named_like_a_meta_tool_does_not_shadow_it(): void
    {
        $manifest = (new SkillManifest('test', 'now', [
            $this->skill(PlannerToolSchema::FINAL_ANSWER, inputs: []),
        ]))->forChannels(['web']);

        $names = array_column($this->schema->declarationsFor($manifest), 'name');
        self::assertContains(PlannerToolSchema::FINAL_ANSWER, $names);
        self::assertContains(PlannerToolSchema::FINAL_ANSWER . '_2', $names);

        // The reserved name still maps to the real meta tool, not the skill.
        $metaCall = $this->schema->mapToolCall(
            ['name' => PlannerToolSchema::FINAL_ANSWER, 'arguments' => ['message' => 'Done.']],
            $manifest,
        );
        self::assertSame(PlannerResponseType::Answer, $metaCall->type);

        // The skill is still reachable under its disambiguated name.
        $skillCall = $this->schema->mapToolCall(
            ['name' => PlannerToolSchema::FINAL_ANSWER . '_2', 'arguments' => []],
            $manifest,
        );
        self::assertSame(PlannerResponseType::ProposeSkill, $skillCall->type);
        self::assertSame(PlannerToolSchema::FINAL_ANSWER, $skillCall->skill);
    }

    /**
     * @param array<string, array{type: string, required: bool, description: string}> $inputs
     */
    private function skill(string $name, array $inputs): SkillEntry
    {
        return new SkillEntry(
            name: $name,
            sourceCommand: $name,
            summary: 'Summary of ' . $name,
            useWhen: 'When testing.',
            avoidWhen: 'Never.',
            riskLevel: AiRiskLevel::Low,
            confirmation: AiConfirmationMode::Never,
            supportsDryRun: false,
            argumentPolicy: AiArgumentPolicy::Allowlisted,
            inputs: $inputs,
            channels: ['web'],
            executionKind: AiExecutionKind::DirectCommand,
        );
    }

    /**
     * @param list<array{name: string, description: string, parameters: array<string, mixed>}> $declarations
     * @return array{name: string, description: string, parameters: array<string, mixed>}
     */
    private function declarationNamed(array $declarations, string $name): array
    {
        foreach ($declarations as $declaration) {
            if ($declaration['name'] === $name) {
                return $declaration;
            }
        }

        self::fail("No declaration named {$name}.");
    }
}
