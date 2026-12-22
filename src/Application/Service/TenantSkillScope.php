<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolTenantScope;
use Semitexa\Core\Tool\UnknownAppException;
use Semitexa\Assistant\Attribute\AsAiSkill;
use Semitexa\Assistant\Domain\Model\ScopedSkillManifest;
use Semitexa\Assistant\Domain\Model\SkillManifest;
use Semitexa\Assistant\Domain\Model\SkillScope;

/**
 * Builds the skill manifest one scope is allowed to see.
 *
 * A skill belongs to whichever module declares it, and modules are mapped to
 * tenants by TENANT_*_MODULES in the environment. That gives three cases, and
 * the third is the one worth stating plainly:
 *
 *  - the module is mapped to tenants → only those tenants' admins get it;
 *  - the module ships with the framework (a semitexa/* package: the OS
 *    shell's own notes, calendar, theme and locale skills) → everyone gets it,
 *    because those act on the console and the session, not on site content;
 *  - the module is a PROJECT module mapped to no tenant → the operator only.
 *
 * Whatever its module, a skill marked `operatorOnly` is the operator's only.
 *
 * That last rule is the important one. Left as "unmapped means shared" — which
 * reads as the generous, obvious default — a project's own cross-site tooling
 * (server commands, the client registry, anything under src/modules that was
 * never listed for a tenant) lands in every site admin's manifest. It is
 * precisely the module nobody scoped that is most likely to be dangerous.
 *
 * The module rule is core's {@see ToolTenantScope::moduleAllows()}, the one
 * the MCP endpoint applies to tools, so a skill and a tool of one module are
 * scoped alike.
 *
 * A skill that is an app, or part of one, follows what the site says about that
 * app ({@see AppAccessRule::decideForSite()}): off takes it out of the manifest
 * whatever its module, on puts it in even for a project module never listed for
 * the tenant, and a site that says nothing leaves the module rule. A restricted
 * app stays in: the manifest is the site's and has no person, so whoever runs a
 * skill for one asks {@see AppAccessRule::decide()} for them.
 */
#[AsService]
final class TenantSkillScope
{
    #[WorkerState('The apps of the running code and which app a skill belongs to: derived from code, read once per worker; holds no request data.')]
    private static ?AppCatalog $apps = null;

    /** Where each site's app state is kept (semitexa/platform-user); absent in an install that keeps none. */
    #[InjectAsReadonly(optional: true)]
    protected AppAccessInterface $appAccess;

    /**
     * The skills this scope owns that are exposed on at least one of $channels.
     *
     * $channels is required on purpose. Every caller of the old single-argument
     * form was left to remember the filter, and they did not agree: the OS runner
     * narrowed to web+ui, the terminal re-implemented a console filter inline, the
     * dialog handler leaned on isUi(), and the shell filtered nothing at all — so
     * it listed console-only skills as things the admin could run while the runner
     * refused to execute them. A surface is not an afterthought to a manifest; it
     * decides what the manifest MEANS.
     *
     * Genuinely want everything? Say so with {@see manifestForEveryChannel()}.
     *
     * @param list<string> $channels
     */
    public function manifestFor(SkillScope $scope, array $channels): ScopedSkillManifest
    {
        return $this->buildFor($scope)->forChannels($channels);
    }

    /**
     * Every skill this scope owns, on every channel, unscoped.
     *
     * For tooling that inspects the whole surface — manifest dumps, docs, audits.
     * Never for planning or listing: see {@see manifestFor()}.
     */
    public function manifestForEveryChannel(SkillScope $scope): SkillManifest
    {
        return $this->buildFor($scope);
    }

    private function buildFor(SkillScope $scope): SkillManifest
    {
        return (new SkillRegistry(new ClassDiscovery()))->buildManifestFromClasses($this->classesFor($scope));
    }

    /**
     * @return list<class-string>
     */
    public function classesFor(SkillScope $scope, ?ClassDiscovery $discovery = null): array
    {
        $all = SkillRegistry::skillClasses($discovery ?? new ClassDiscovery());

        if ($scope->unrestricted) {
            return $all;
        }

        $tenantId = (string) $scope->tenantId;
        $modules = new ToolTenantScope();

        $kept = [];
        $apps = $discovery === null ? self::$apps ??= new AppCatalog() : new AppCatalog($discovery);
        $rule = new AppAccessRule(isset($this->appAccess) ? $this->appAccess : null);
        /** @var array<string, AppAccessDecision> $said by app name: one read per app per manifest */
        $said = [];
        foreach ($all as $class) {
            if (self::isOperatorOnly($class)) {
                continue;
            }
            $moduleRule = $modules->moduleAllows($class, $tenantId);
            try {
                $app = $apps->appOf($class);
            } catch (UnknownAppException) {
                continue; // part of an app nobody can vouch for: AppCatalog::problems() names it
            }
            if ($app !== null) {
                $asApp = $apps->find($app);
                if ($asApp === null) {
                    continue;
                }
                // The root site's rows are kept under '', the name CallerToolProvider and platform-user give it.
                $said[$app] ??= $rule->decideForSite($asApp, $tenantId === 'default' ? '' : $tenantId);
                $moduleRule = $said[$app]->opens($moduleRule);
            }
            if ($moduleRule) {
                $kept[] = $class;
            }
        }

        return $kept;
    }

    /**
     * Whether $class is marked `operatorOnly`. Read from the attribute's named
     * arguments without building it (that resolves its env-driven fields);
     * only an attribute written with positional arguments is built, and one
     * that cannot be is hidden: SkillRegistry drops it anyway.
     *
     * @param class-string $class
     */
    public static function isOperatorOnly(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }

        $ref = new \ReflectionClass($class);
        // IS_INSTANCEOF autoloads every attribute on the class; one whose class
        // cannot load throws here. Fail closed, not out of the whole tenant
        // manifest (review, assistant#1).
        try {
            $attributes = [...$ref->getAttributes(AsTool::class), ...$ref->getAttributes(AsApp::class), ...$ref->getAttributes(AsAiSkill::class, \ReflectionAttribute::IS_INSTANCEOF)];
        } catch (\Throwable) {
            return true;
        }
        foreach ($attributes as $attribute) {
            // An argument that cannot be read (an undefined constant) fails
            // closed, as an attribute that cannot be built does below; it
            // used to throw out of the whole tenant manifest (review, assistant#1).
            try {
                $arguments = $attribute->getArguments();
            } catch (\Throwable) {
                return true;
            }
            if (array_key_exists('operatorOnly', $arguments)) {
                if ((bool) $arguments['operatorOnly']) {
                    return true;
                }
                continue;
            }
            if (array_filter(array_keys($arguments), 'is_int') === []) {
                continue;
            }
            try {
                if ($attribute->newInstance()->operatorOnly) {
                    return true;
                }
            } catch (\Throwable) {
                return true;
            }
        }

        return false;
    }
}
