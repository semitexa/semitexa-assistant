<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Tests\Unit\Scope;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Application\Service\TenantSkillScope;
use Semitexa\Assistant\Domain\Model\SkillScope;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\PartOfApp;

/** tk-app-access-manifest: a tenant's manifest follows what the site says about an app. */
final class TenantSkillScopeAppAccessTest extends TestCase
{
    private const ALL = [ShopToolFixture::class, LooseToolFixture::class, ShopAppFixture::class];

    /** @var array<string, string> the install's own TENANT_*_MODULES, put back afterwards */
    private array $mappings = [];

    protected function setUp(): void
    {
        $this->mappings = array_filter(getenv(), static fn (string $key): bool => preg_match('/^TENANT_[A-Z0-9_]+?_MODULES$/', $key) === 1, ARRAY_FILTER_USE_KEY);
        foreach (array_keys($this->mappings) as $key) {
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        putenv('TENANT_CLINIC_MODULES');
        foreach ($this->mappings as $key => $value) {
            putenv($key . '=' . $value);
        }
    }

    #[Test]
    public function an_app_the_site_turned_off_leaves_with_its_tools(): void
    {
        self::assertSame(self::ALL, $this->classes('museum', null), 'the site says nothing: the module rule, which gives a packaged module to all');
        self::assertSame([LooseToolFixture::class], $this->classes('museum', AppSiteState::Off));
        self::assertSame(self::ALL, $this->classes('museum', AppSiteState::Restricted), 'who of the site opens it is asked per person');
    }

    /** These fixtures' module belongs to another tenant here: nothing of it is the museum's, but the app its site has on. */
    #[Test]
    public function an_app_the_site_has_on_enters_whatever_its_module(): void
    {
        putenv('TENANT_CLINIC_MODULES=assistant');

        self::assertSame([], $this->classes('museum', null));
        self::assertSame([], $this->classes('museum', AppSiteState::Off));
        self::assertSame([ShopToolFixture::class, ShopAppFixture::class], $this->classes('museum', AppSiteState::On));
    }

    #[Test]
    public function the_root_site_is_asked_about_by_its_own_name_and_once_per_app(): void
    {
        $access = $this->access(AppSiteState::On);
        $this->scope($access)->classesFor(SkillScope::forTenant('default'), $this->discovery());

        self::assertSame([['shop-fixture', '']], $access->asked);
    }

    /** The operator's manifest is every site's and no site's: nothing a site says narrows it. */
    #[Test]
    public function no_site_is_asked_for_the_operator(): void
    {
        $access = $this->access(AppSiteState::Off);

        self::assertSame(self::ALL, $this->scope($access)->classesFor(SkillScope::unrestricted(), $this->discovery()));
        self::assertSame([], $access->asked);
    }

    /** @return list<class-string> */
    private function classes(string $tenantId, ?AppSiteState $state): array
    {
        return $this->scope($this->access($state))->classesFor(SkillScope::forTenant($tenantId), $this->discovery());
    }

    private function scope(AppAccessInterface $access): TenantSkillScope
    {
        $scope = new TenantSkillScope();
        (new \ReflectionProperty($scope, 'appAccess'))->setValue($scope, $access);

        return $scope;
    }

    /** @return AppAccessInterface&object{asked: list<array{string, string}>} */
    private function access(?AppSiteState $state): AppAccessInterface
    {
        return new class ($state) implements AppAccessInterface {
            /** @var list<array{string, string}> */
            public array $asked = [];

            public function __construct(private readonly ?AppSiteState $state)
            {
            }

            public function siteState(string $app, string $tenantId): ?AppSiteState
            {
                $this->asked[] = [$app, $tenantId];

                return $this->state;
            }

            public function granted(string $app, string $tenantId, string $accountId): bool
            {
                throw new \LogicException('a manifest has no person');
            }
        };
    }

    private function discovery(): ClassDiscovery
    {
        return new class extends ClassDiscovery {
            public function findClassesWithAttribute(string $attributeClass): array
            {
                return match ($attributeClass) {
                    AsApp::class => [ShopAppFixture::class],
                    AsTool::class => [ShopToolFixture::class, LooseToolFixture::class],
                    PartOfApp::class => [ShopToolFixture::class],
                    default => [],
                };
            }

            public function findClassesWithAttributeInstanceof(string $attributeClass): array
            {
                return [];
            }
        };
    }
}

#[AsApp(name: 'shop-fixture', title: 'Shop', entry: '/fixture/shop')]
final class ShopAppFixture
{
}

#[AsTool(name: 'shop-tool-fixture', description: 'Part of the shop.')]
#[PartOfApp(ShopAppFixture::class)]
final class ShopToolFixture
{
}

#[AsTool(name: 'loose-tool-fixture', description: 'No app\'s.')]
final class LooseToolFixture
{
}
