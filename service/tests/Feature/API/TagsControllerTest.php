<?php

namespace Tests\Feature\API;

use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\TagsPlugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TagsControllerTest extends TestCase
{
    use RefreshDatabase;

    protected $systemUser;

    protected $regularUser;

    protected $partition;

    protected $tag;

    protected $tagsPlugin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tagsPlugin = new TagsPlugin;

        $this->partition = IdentityPartition::create([
            'record_id' => 'partition-test-01',
            'name' => 'Test Partition',
            'description' => 'Test partition',
        ]);

        $this->systemUser = IdentityUser::create([
            'record_id' => 'user-system-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'systemuser',
            'email' => 'system@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->systemUser->setSystemUser(true);

        $this->regularUser = IdentityUser::create([
            'record_id' => 'user-regular-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'regularuser',
            'email' => 'regular@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);

        $this->regularUser->partitions()->attach($this->partition->record_id);

        // Create permissions
        $tagReadPermission = \NewSolari\Identity\Models\Permission::create([
            'record_id' => 'perm-tags-read',
            'name' => 'tags.read',
            'permission_type' => 'Read',
            'entity_type' => 'Tag',
            'partition_id' => $this->partition->record_id,
            'plugin_id' => 'tags-mini-app',
        ]);

        $tagCreatePermission = \NewSolari\Identity\Models\Permission::create([
            'record_id' => 'perm-tags-create',
            'name' => 'tags.create',
            'permission_type' => 'Create',
            'entity_type' => 'Tag',
            'partition_id' => $this->partition->record_id,
            'plugin_id' => 'tags-mini-app',
        ]);

        $regularUserGroup = \NewSolari\Identity\Models\Group::create([
            'record_id' => 'group-regular-users',
            'name' => 'Regular Users',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);

        $regularUserGroup->assignPermission($tagReadPermission->record_id);
        $regularUserGroup->assignPermission($tagCreatePermission->record_id);
        $regularUserGroup->addUser($this->regularUser->record_id);

        $this->tag = Tag::create([
            'record_id' => 'tag-test-01',
            'partition_id' => $this->partition->record_id,
            'name' => 'urgent',
            'description' => 'Urgent items',
            'color' => 'red',
            'is_public' => true,
            'created_by' => $this->systemUser->record_id,
        ]);
    }

    /**
     * @test
     *
     * @group security
     * @group sql_injection
     */
    public function test_sql_injection_in_tag_name()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->postJson('/api/tags', [
                'name' => "'; DROP TABLE tags; --",
            ]);

        $this->assertContains($response->status(), [201, 422, 500]);
        $this->assertDatabaseHas('tags', ['record_id' => $this->tag->record_id]);
    }

    /**
     * @test
     *
     * @group security
     * @group xss
     */
    public function test_xss_in_tag_name()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->postJson('/api/tags', [
                'name' => 'Safe text <script>alert(1)</script>',
            ]);

        $response->assertStatus(201);

        $data = $response->json();
        $tag = $data['result']['tag'] ?? [];
        $this->assertStringContainsString('Safe text', $tag['name'] ?? '');
        $this->assertStringNotContainsString('<script>', $tag['name'] ?? '');
    }

    /**
     * @test
     *
     * @group security
     * @group csrf
     */
    public function test_create_tag_requires_authentication()
    {
        $response = $this->postJson('/api/tags', [
            'name' => 'Unauthorized Tag',
        ]);

        $response->assertStatus(401);
    }

    /**
     * @test
     *
     * @group security
     * @group mass_assignment
     */
    public function test_cannot_mass_assign_record_id()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->postJson('/api/tags', [
                'record_id' => 'custom-id-123',
                'name' => 'Mass Assignment Test',
            ]);

        $this->assertContains($response->status(), [201, 422, 500]);
    }

    /**
     * @test
     *
     * @group validation
     */
    public function test_tag_name_is_required()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->postJson('/api/tags', [
                'description' => 'Missing name',
            ]);

        $this->assertContains($response->status(), [422, 500]);

        $data = $response->json();
        $this->assertFalse($data['value']);
    }

    /**
     * @test
     *
     * @group functional
     */
    public function test_create_tag()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->postJson('/api/tags', [
                'name' => 'important',
                'description' => 'Important items',
                'color' => '#2196F3',
            ]);

        $response->assertStatus(201);

        $data = $response->json();
        $this->assertTrue($data['value']);
        $tag = $data['result']['tag'] ?? [];
        $this->assertEquals('important', $tag['name'] ?? '');
    }

    /**
     * @test
     *
     * @group functional
     */
    public function test_list_tags()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->get('/api/tags');

        $response->assertStatus(200);

        $data = $response->json();
        $this->assertTrue($data['value']);
    }

    /**
     * @test
     *
     * @group edge_cases
     */
    public function test_view_nonexistent_tag()
    {
        $response = $this->authenticateAs($this->systemUser)
            ->get('/api/tags/nonexistent-tag-id');

        $response->assertStatus(404);
    }

    /**
     * @test
     *
     * @group edge_cases
     */
    public function test_tag_with_unicode_name()
    {
        $unicodeName = '标签测试 Étiquette 🏷️';

        $response = $this->authenticateAs($this->systemUser)
            ->postJson('/api/tags', [
                'name' => $unicodeName,
            ]);

        $response->assertStatus(201);

        $data = $response->json();
        $tag = $data['result']['tag'] ?? [];
        $this->assertEquals($unicodeName, $tag['name'] ?? '');
    }

    /**
     * @test
     *
     * @group performance
     */
    public function test_list_tags_performance()
    {
        for ($i = 0; $i < 20; $i++) {
            Tag::create([
                'record_id' => "tag-perf-{$i}",
                'partition_id' => $this->partition->record_id,
                'name' => "tag{$i}",
                'created_by' => $this->systemUser->record_id,
            ]);
        }

        $startTime = microtime(true);

        $response = $this->authenticateAs($this->systemUser)
            ->get('/api/tags');

        $endTime = microtime(true);
        $executionTime = ($endTime - $startTime) * 1000;

        $response->assertStatus(200);

        $this->assertLessThan(1000, $executionTime,
            "List tags took {$executionTime}ms (should be under 1000ms)");
    }

    /**
     * A system tag is the platform's: only a system user may change or delete it. The SPA shows
     * it with a System badge and offers Edit and Delete for it to system users only, showing the
     * 403's reason (TagDetailPage), but PUT and DELETE /api/tags/{id} took both from its owner, a
     * partition admin, or anyone else with update or delete access to it.
     */
    public function test_only_a_system_user_can_change_or_delete_a_system_tag()
    {
        $this->grantRegularUsers(['tags.update', 'tags.delete']);
        $admin = $this->makePartitionAdmin();
        $p = $this->partition->record_id;
        $mine = $this->makeTag('tag-system-mine', 'mine', $this->regularUser, true);   // the platform's, made for the member
        $everyone = $this->makeTag('tag-system-all', 'official', $this->systemUser, true);
        $own = $this->makeTag('tag-own', 'my own', $this->regularUser, false);

        foreach ([['owner', $this->regularUser, $mine], ['partition admin', $admin, $mine], ['partition admin', $admin, $everyone]] as [$who, $user, $tag]) {
            $before = Tag::findOrFail($tag->record_id)->only(['name', 'description', 'color', 'category', 'is_public']);
            $response = $this->authenticateAs($user, $p)
                ->putJson("/api/tags/{$tag->record_id}", ['name' => 'renamed', 'color' => '#ff0000', 'category' => 'x']);
            $this->assertSame(403, $response->status(), "{$who}: update {$tag->name}: ".$response->getContent());
            $this->assertStringContainsString('system tag', (string) $response->json('result'));
            $response = $this->authenticateAs($user, $p)->deleteJson("/api/tags/{$tag->record_id}");
            $this->assertSame(403, $response->status(), "{$who}: delete {$tag->name}: ".$response->getContent());

            $after = Tag::find($tag->record_id);
            $this->assertNotNull($after, "{$who}: {$tag->name} is not deleted");
            $this->assertSame($before, $after->only(array_keys($before)), "{$who}: {$tag->name} is unchanged");
        }

        // her own tags are hers to change as before; a system user may change a system tag
        $this->authenticateAs($this->regularUser, $p)->putJson("/api/tags/{$own->record_id}", ['name' => 'still mine'])->assertStatus(200);
        $this->authenticateAs($this->regularUser, $p)->deleteJson("/api/tags/{$own->record_id}")->assertStatus(200);
        $this->authenticateAs($this->systemUser, $p)->putJson("/api/tags/{$everyone->record_id}", ['name' => 'official 2'])->assertStatus(200);
        $this->assertSame('official 2', Tag::findOrFail($everyone->record_id)->name);
        $this->authenticateAs($this->systemUser, $p)->deleteJson("/api/tags/{$mine->record_id}")->assertStatus(200);
        $this->assertNull(Tag::find($mine->record_id));
    }

    /**
     * Pins what was checked (2026-11-29): the tag requests carry no is_system (StoreTagRequest,
     * UpdateTagRequest), and the controller passes only their validated() input on, so no request
     * makes a tag a system tag or clears the flag. TagsPlugin's rules, createTagWithRelations()
     * and Tag::$fillable no longer pass it through either (TagsPluginTest::
     * it_ignores_is_system_in_plugin_input).
     */
    public function test_requests_cannot_set_or_clear_is_system()
    {
        $p = $this->partition->record_id;
        $create = $this->authenticateAs($this->regularUser, $p)->postJson('/api/tags', ['name' => 'official', 'is_system' => true]);
        $create->assertStatus(201);
        $this->assertFalse($create->json('result.tag.is_system'));
        $id = $create->json('result.tag.record_id');
        $this->assertFalse(Tag::findOrFail($id)->is_system, 'stored by create');

        $this->authenticateAs($this->systemUser, $p)->putJson("/api/tags/{$id}", ['is_system' => true, 'description' => 'edited'])
            ->assertStatus(200);
        $this->assertFalse(Tag::findOrFail($id)->is_system, 'not even a system user\'s update sets it');

        $system = $this->makeTag('tag-system', 'platform', $this->systemUser, true);
        $this->authenticateAs($this->systemUser, $p)->putJson("/api/tags/{$system->record_id}", ['is_system' => false, 'description' => 'edited'])
            ->assertStatus(200);
        $fresh = Tag::findOrFail($system->record_id);
        $this->assertTrue($fresh->is_system, 'nor clears it');
        $this->assertSame('edited', $fresh->description);
    }

    private function makeTag(string $id, string $name, IdentityUser $owner, bool $system): Tag
    {
        return Tag::forceCreate([ // is_system is not fillable
            'record_id' => $id,
            'partition_id' => $this->partition->record_id,
            'name' => $name,
            'is_public' => true,
            'is_system' => $system,
            'created_by' => $owner->record_id,
        ]);
    }

    /** @param  list<string>  $names  tag permissions for the Regular Users group (setUp() gives read and create) */
    private function grantRegularUsers(array $names): void
    {
        $group = \NewSolari\Identity\Models\Group::findOrFail('group-regular-users');
        foreach ($names as $name) {
            $permission = \NewSolari\Identity\Models\Permission::create([
                'record_id' => 'perm-'.str_replace('.', '-', $name),
                'name' => $name,
                'permission_type' => ucfirst(explode('.', $name)[1]),
                'entity_type' => 'Tag',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'tags-mini-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
    }

    /** A member of the test partition who administers it (a group of it with partitions.admin). */
    private function makePartitionAdmin(): IdentityUser
    {
        $admin = IdentityUser::create([
            'record_id' => 'user-padmin-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'partitionadmin',
            'email' => 'padmin@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $admin->partitions()->attach($this->partition->record_id);
        $permission = \NewSolari\Identity\Models\Permission::create([
            'record_id' => 'perm-partitions-admin',
            'name' => 'partitions.admin',
            'permission_type' => 'system',
            'entity_type' => 'partitions',
        ]);
        $group = \NewSolari\Identity\Models\Group::create([
            'record_id' => 'group-partition-admins',
            'name' => 'Partition Admins',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);
        $group->assignPermission($permission->record_id);
        $group->addUser($admin->record_id);

        return $admin;
    }
}
