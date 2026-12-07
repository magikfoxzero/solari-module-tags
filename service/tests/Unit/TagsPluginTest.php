<?php

namespace Tests\Unit;

use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\TagsPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class TagsPluginTest extends TestCase
{
    use RefreshDatabase;

    protected $plugin;

    protected $user;

    protected $partition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plugin = new TagsPlugin;

        $this->partition = IdentityPartition::create([
            'record_id' => 'tags-test-partition',
            'name' => 'Tags Test Partition',
            'description' => 'Test partition for tags plugin',
        ]);

        $this->user = IdentityUser::create([
            'record_id' => 'tags-test-user',
            'username' => 'tagstestuser',
            'email' => 'tagstest@example.com',
            'password_hash' => 'password',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
    }

    #[Test]
    public function it_can_get_plugin_metadata()
    {
        $this->assertEquals('tags-mini-app', $this->plugin->getId());
        $this->assertEquals('Tags', $this->plugin->getName());
        $this->assertNotEmpty($this->plugin->getDescription());
    }

    #[Test]
    public function it_can_get_data_model()
    {
        $model = $this->plugin->getDataModel();
        $this->assertEquals(Tag::class, $model);
    }

    #[Test]
    public function it_can_get_validation_rules()
    {
        $rules = $this->plugin->getValidationRules();
        $this->assertIsArray($rules);
        $this->assertArrayHasKey('name', $rules);
        $this->assertArrayHasKey('is_public', $rules);
    }

    #[Test]
    public function it_can_create_a_tag_with_relations()
    {
        $tagData = [
            'name' => 'Test Tag',
            'description' => 'Test description',
            'color' => '#FF0000',
            'is_public' => false,
        ];

        $tag = $this->plugin->createTagWithRelations($tagData, $this->user);

        $this->assertInstanceOf(Tag::class, $tag);
        $this->assertEquals('Test Tag', $tag->name);
        $this->assertEquals($this->user->record_id, $tag->created_by);
    }

    #[Test]
    public function it_validates_required_fields_when_creating_tag()
    {
        $this->expectException(\Exception::class);

        $invalidData = [
            'description' => 'Missing name',
        ];

        $this->plugin->createTagWithRelations($invalidData, $this->user);
    }

    #[Test]
    public function it_can_get_tags_query()
    {
        $query = $this->plugin->getTagsQuery($this->user);
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Builder::class, $query);
    }

    #[Test]
    public function it_can_apply_search_filter()
    {
        $query = Tag::query();
        $this->plugin->applySearchFilter($query, 'test');

        $sql = $query->toSql();
        $this->assertStringContainsString('name', $sql);
        $this->assertStringContainsString('LIKE', $sql);
    }

    #[Test]
    public function it_can_export_tags_data()
    {
        Tag::create([
            'record_id' => (string) \Str::uuid(),
            'name' => 'Export Test Tag',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->user->record_id,
            'is_public' => true,
        ]);

        $exportData = $this->plugin->exportTags($this->user, [], 'json');

        $this->assertIsArray($exportData);
        $this->assertEquals('json', $exportData['format']);
        $this->assertIsArray($exportData['data']);
    }

    #[Test]
    public function it_can_get_statistics()
    {
        Tag::create([
            'record_id' => (string) \Str::uuid(),
            'name' => 'Stats Test Tag',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->user->record_id,
            'is_public' => false,
            'is_system' => false,
        ]);

        $stats = $this->plugin->getStatistics($this->user);

        $this->assertIsArray($stats);
        $this->assertArrayHasKey('total_tags', $stats);
        $this->assertArrayHasKey('public_tags', $stats);
        $this->assertArrayHasKey('system_tags', $stats);
        $this->assertArrayHasKey('total_usage', $stats);
    }

    /**
     * usage_count is counted when read, not stored (W4-13): a tag read with the list query's
     * withUsageCount() and one read alone answer the same live tagged_with links. (The
     * increment / decrement methods of the stored count, which nothing called, are gone.)
     */
    #[Test]
    public function it_counts_usage_when_read()
    {
        $tag = Tag::create([
            'record_id' => (string) \Str::uuid(),
            'name' => 'Usage Test',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->user->record_id,
        ]);
        foreach (['note-1', 'note-2'] as $noteId) {
            \NewSolari\Core\Entity\Models\EntityRelationship::create([
                'source_type' => 'note', 'source_id' => $noteId, 'target_type' => 'tag', 'target_id' => $tag->record_id,
                'relationship_type' => 'tagged_with', 'partition_id' => $this->partition->record_id, 'created_by' => $this->user->record_id,
            ]);
        }

        $this->assertSame(2, Tag::findOrFail($tag->record_id)->usage_count, 'counted for a tag read alone');
        $this->assertSame(2, Tag::query()->withUsageCount()->findOrFail($tag->record_id)->usage_count, 'loaded with the row');
        $this->assertSame(2, Tag::findOrFail($tag->record_id)->toArray()['usage_count'] ?? null, 'in its JSON');
        $this->assertFalse(method_exists($this->plugin, 'incrementUsageCount'), 'no stored count to increment');
    }

    /**
     * Only a system user may change or delete a system tag, through the plugin too: its owner may
     * change and delete every other tag of hers, so updateDataItem()/deleteDataItem() took both
     * from her (and from partition admins).
     */
    #[Test]
    public function it_lets_only_a_system_user_change_or_delete_a_system_tag()
    {
        $member = IdentityUser::create([
            'record_id' => 'tags-test-member',
            'username' => 'tagsmember',
            'email' => 'tagsmember@example.com',
            'password_hash' => 'password',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);
        // read back, as a request loads it: the created model lacks the columns left to their
        // defaults, which an update would then write as null. forceCreate:
        // is_system is not fillable
        $make = fn (string $name, bool $system) => Tag::findOrFail(Tag::forceCreate([
            'record_id' => (string) \Str::uuid(),
            'name' => $name,
            'partition_id' => $this->partition->record_id,
            'created_by' => $member->record_id, // the member owns both
            'is_system' => $system,
        ])->record_id);
        $own = $make('Mine', false);
        $system = $make('Platform', true);

        foreach (['update' => fn () => $this->plugin->updateDataItem($system, ['name' => 'Renamed'], $member),
            'delete' => fn () => $this->plugin->deleteDataItem($system, $member)] as $what => $call) {
            try {
                $call();
                $this->fail("{$what}: not refused");
            } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
                $this->assertStringContainsString('system tag', $e->getMessage(), $what);
            }
        }
        $fresh = Tag::find($system->record_id); // not fresh(): that reads a deleted row too
        $this->assertNotNull($fresh, 'not deleted');
        $this->assertSame('Platform', $fresh->name, 'unchanged');

        // her own tag is hers to change as before; a system user may change the system tag
        $this->assertTrue($this->plugin->updateDataItem($own, ['name' => 'Still mine'], $member));
        $this->assertTrue($this->plugin->updateDataItem($system, ['name' => 'Renamed'], $this->user));
        $this->assertSame('Renamed', Tag::find($system->record_id)?->name);
        $this->assertTrue($this->plugin->deleteDataItem($system, $this->user));
        $this->assertNull(Tag::find($system->record_id), 'deleted by the system user');
        $this->assertTrue($this->plugin->deleteDataItem($own, $member));
    }

    /**
     * The plugin path ignores is_system, as the HTTP one does (TagsControllerTest::
     * test_requests_cannot_set_or_clear_is_system): createTagWithRelations() copied it from its
     * input, getValidationRules() kept it for updateDataItem(), and Tag::$fillable let it through,
     * so any caller passing raw input — a future endpoint, an import — made or unmade a system
     * tag, even for a non-system user. Not even a system user's input sets or clears it now.
     */
    #[Test]
    public function it_ignores_is_system_in_plugin_input()
    {
        $member = IdentityUser::create([
            'record_id' => 'tags-test-flag-member',
            'username' => 'tagsflagmember',
            'email' => 'tagsflagmember@example.com',
            'password_hash' => 'password',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);
        $member->partitions()->attach($this->partition->record_id);
        $group = \NewSolari\Identity\Models\Group::create([
            'record_id' => 'tags-test-flag-group', 'name' => 'Taggers', 'partition_id' => $this->partition->record_id, 'is_active' => true,
        ]);
        foreach (['create', 'update'] as $action) {
            $permission = \NewSolari\Identity\Models\Permission::create([
                'record_id' => "tags-test-flag-{$action}", 'name' => "tags.{$action}", 'permission_type' => ucfirst($action),
                'entity_type' => 'Tag', 'partition_id' => $this->partition->record_id, 'plugin_id' => 'tags-mini-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $group->addUser($member->record_id);

        foreach (['member' => $member, 'system user' => $this->user] as $who => $user) {
            $tag = $this->plugin->createTagWithRelations(['name' => "Asked by {$who}", 'is_system' => true], $user);
            $this->assertFalse($tag->is_system, "{$who}: create");
            $this->assertFalse(Tag::findOrFail($tag->record_id)->is_system, "{$who}: stored by create");

            $this->plugin->updateDataItem(Tag::findOrFail($tag->record_id), ['is_system' => true, 'description' => 'edited'], $user);
            $stored = Tag::findOrFail($tag->record_id);
            $this->assertFalse($stored->is_system, "{$who}: update cannot set it");
            $this->assertSame('edited', $stored->description, "{$who}: the rest of the update applies");
        }

        // nor can an update clear it (a system tag: set explicitly, never from input)
        $system = Tag::findOrFail(Tag::forceCreate([
            'record_id' => (string) \Str::uuid(),
            'name' => 'Platform',
            'partition_id' => $this->partition->record_id,
            'created_by' => $this->user->record_id,
            'is_system' => true,
        ])->record_id);
        $this->plugin->updateDataItem($system, ['is_system' => false, 'description' => 'edited'], $this->user);
        $this->assertTrue(Tag::findOrFail($system->record_id)->is_system, 'update cannot clear it');

        // and a new tag carries the default before it is read back
        $this->assertFalse((new Tag)->is_system);
        $this->assertArrayNotHasKey('is_system', $this->plugin->getValidationRules());
    }
}
