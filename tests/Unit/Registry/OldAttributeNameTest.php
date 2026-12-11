<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Unit\Registry;

use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\SkillRegistry;
use Semitexa\Assistant\Application\Service\TenantSkillScope;

/**
 * A project not yet moved to Semitexa\Assistant still writes
 * #[Semitexa\Llm\Attribute\AsAiSkill]. The llm shim aliases that name to the
 * new class, but a reflection match by name misses an alias: the skill
 * vanished from the manifest and operatorOnly was read as false, so the
 * skill reached tenants (Fable review, assistant#1).
 */
final class OldAttributeNameTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists('Semitexa\\Llm\\Attribute\\AsAiSkill')) {
            self::fail('semitexa/llm\'s deprecated-aliases shim is not loaded; the old attribute name cannot resolve.');
        }
    }

    public function test_a_skill_written_with_the_old_attribute_name_is_registered(): void
    {
        $entry = (new SkillRegistry())->buildManifestFromClasses([OldNameSkillFixture::class])->findSkill('old-name');

        self::assertNotNull($entry, 'the skill is in the manifest');
        self::assertSame('Written with the attribute\'s old name.', $entry->summary);
    }

    public function test_operator_only_under_the_old_attribute_name_is_kept(): void
    {
        self::assertTrue(TenantSkillScope::isOperatorOnly(OldNameOperatorOnlyFixture::class));
        self::assertFalse(TenantSkillScope::isOperatorOnly(OldNameSkillFixture::class), 'and a skill for everybody stays so');
    }
}

// @phpstan-ignore class.notFound (the old name exists only as the llm shim's alias)
#[\Semitexa\Llm\Attribute\AsAiSkill(allowed: true, name: 'old-name', summary: 'Written with the attribute\'s old name.', channels: ['console'])]
final class OldNameSkillFixture implements \Semitexa\Assistant\Domain\Contract\InvocableSkillInterface
{
    public function invoke(array $arguments): string { return 'ok'; }
}

// @phpstan-ignore class.notFound (the old name exists only as the llm shim's alias)
#[\Semitexa\Llm\Attribute\AsAiSkill(allowed: true, name: 'old-name-operator', channels: ['ui'], operatorOnly: true)]
final class OldNameOperatorOnlyFixture
{
}
