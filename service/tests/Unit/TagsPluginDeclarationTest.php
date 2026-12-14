<?php

namespace Tests\Unit;

use NewSolari\Tags\TagsPlugin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the plugin declares through core's PluginInterface (MUT8-KNOW, wave 8): it is a mini-app that
 * initializes, and it names the permissions its routes check, its routes and its table. The
 * permission list must cover every `permission:tags.*` middleware of routes/api.php.
 */
class TagsPluginDeclarationTest extends TestCase
{
    private const PERMISSIONS = [
        'tags.create',
        'tags.read',
        'tags.update',
        'tags.delete',
        'tags.manage',
        'tags.export',
    ];

    #[Test]
    public function test_the_plugin_is_a_mini_app_that_initializes(): void
    {
        $plugin = new TagsPlugin;

        $this->assertSame('mini-app', $plugin->getType());
        $this->assertTrue($plugin->initialize());
    }

    #[Test]
    public function test_every_permission_the_routes_check_is_declared(): void
    {
        $routes = (string) file_get_contents(dirname((string) (new \ReflectionClass(TagsPlugin::class))->getFileName()).'/../routes/api.php');
        preg_match_all('/permission:(tags\.[a-z_]+)/', $routes, $m);

        $this->assertNotEmpty($m[1]);
        $this->assertSame([], array_values(array_diff(array_unique($m[1]), (new TagsPlugin)->getPermissions())));
    }

    // No test of getValidationRules()' record_id rule: MiniAppBase::validateData() removes record_id
    // from the data before it validates (a protected field on create; on update an immutable one,
    // dropped from the rules too), so the rule never meets a value (equivalent/tags.json; MUT8-KNOW
    // engineer, 2026-12-12).
}