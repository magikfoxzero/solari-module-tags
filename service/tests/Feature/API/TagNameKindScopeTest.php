<?php

namespace Tests\Feature\API;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\Requests\StoreTagRequest;
use NewSolari\Tags\Requests\UpdateTagRequest;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tag names are unique by kind (the owner's decision of 2026-12-07, TAGKIND-7; coverage/tags.md
 * TAG-08): system and partition tags share one name space in their partition, and each member's
 * personal tags have their own. A name is refused ("taken") only because of a tag its caller can
 * see: their own personal tags and the partition's system and partition tags.
 *
 * Until then a name was unique in the whole partition (unique(name, partition_id) and the requests'
 * Rule::unique ... where partition_id), so creating or renaming a tag, or making one partition-wide,
 * answered 422 "taken" when ANY member had a tag of that name: member B learnt that member A's
 * private tag "Divorce lawyer" existed (TAGS-7's owner question, WAVE-7-COORD 128-129).
 *
 * The database holds the rule too (migration 2026_12_08_000600: unique(partition_id, name,
 * name_scope), name_scope '' for system and partition tags and the creator for personal ones), and a
 * write that passes validation but meets the index (a race) answers 422, not 500.
 */
class TagNameKindScopeTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'tk-partition';

    private IdentityUser $a;

    private IdentityUser $b;

    private IdentityUser $admin;

    private IdentityUser $sys;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::P, 'name' => 'Kind Partition', 'is_active' => true]);
        $this->a = $this->user('tk-a', 'tkalice');
        $this->b = $this->user('tk-b', 'tkbob');
        $this->admin = $this->user('tk-admin', 'tkadmin');
        $this->sys = $this->user('tk-sys', 'tksys');
        $this->sys->setSystemUser(true);

        $members = Group::create(['record_id' => 'tk-members', 'name' => 'Members', 'partition_id' => self::P, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "tk-perm-{$action}", 'name' => "tags.{$action}", 'permission_type' => ucfirst($action),
                'entity_type' => 'Tag', 'partition_id' => self::P, 'plugin_id' => 'tags-mini-app',
            ]);
            $members->assignPermission($permission->record_id);
        }
        foreach ([$this->a, $this->b, $this->admin] as $user) {
            $members->addUser($user->record_id);
        }
        $admins = Group::create(['record_id' => 'tk-admins', 'name' => 'Admins', 'partition_id' => self::P, 'is_active' => true]);
        $padmin = Permission::create(['record_id' => 'tk-perm-padmin', 'name' => 'partitions.admin', 'permission_type' => 'system', 'entity_type' => 'partitions']);
        $admins->assignPermission($padmin->record_id);
        $admins->addUser($this->admin->record_id);
    }

    // ---- another member's personal tag never blocks a name (each 422 "taken" before TAGKIND-7) ----

    #[Test]
    public function test_another_members_personal_tag_does_not_block_a_personal_tag_of_its_name(): void
    {
        $this->tag('tk-a-divorce', 'Divorce lawyer', $this->a, false);

        $response = $this->as($this->b)->postJson('/api/tags', ['name' => 'Divorce lawyer']);

        $response->assertStatus(201);
        $this->assertFalse($response->json('result.tag.is_public'), 'B\'s own, personal tag');
        $this->assertSame(2, DB::table('tags')->where('name', 'Divorce lawyer')->count(), 'both exist');
    }

    #[Test]
    public function test_another_members_personal_tag_does_not_block_a_partition_tag_of_its_name(): void
    {
        $this->tag('tk-a-gifts', 'Gift ideas', $this->a, false);

        $response = $this->as($this->b)->postJson('/api/tags', ['name' => 'Gift ideas', 'is_public' => true]);

        $response->assertStatus(201);
        $this->assertTrue($response->json('result.tag.is_public'), 'a partition tag');
        $this->assertSame(2, DB::table('tags')->where('name', 'Gift ideas')->count(), 'both exist');
    }

    #[Test]
    public function test_another_members_personal_tag_does_not_block_a_rename(): void
    {
        $this->tag('tk-a-therapist', 'Therapist', $this->a, false);
        $this->tag('tk-b-dentist', 'Dentist', $this->b, false);

        $this->as($this->b)->putJson('/api/tags/tk-b-dentist', ['name' => 'Therapist'])->assertStatus(200);

        $this->assertSame('Therapist', Tag::findOrFail('tk-b-dentist')->name);
    }

    /** The SPA's edit form sends the name with the kind: personal -> partition under the same name. */
    #[Test]
    public function test_another_members_personal_tag_does_not_block_making_a_tag_partition_wide(): void
    {
        $this->tag('tk-a-job', 'Job hunt', $this->a, false);
        $this->tag('tk-b-job', 'Job search', $this->b, false);

        $this->as($this->b)->putJson('/api/tags/tk-b-job', ['name' => 'Job hunt', 'is_public' => true])->assertStatus(200);

        $stored = Tag::findOrFail('tk-b-job');
        $this->assertSame(['Job hunt', true], [$stored->name, $stored->is_public]);
    }

    /** The kind alone (no name sent): checked against the partition's names, others' personal ones aside. */
    #[Test]
    public function test_making_a_tag_partition_wide_without_sending_its_name(): void
    {
        $this->tag('tk-b-plain', 'Reading list', $this->b, false);
        $this->as($this->b)->putJson('/api/tags/tk-b-plain', ['is_public' => true])->assertStatus(200);
        $this->assertTrue(Tag::findOrFail('tk-b-plain')->is_public);

        // a partition tag of that name now exists: another personal "Reading list" may not join it
        $this->tag('tk-a-reading', 'Reading list', $this->a, false);
        $response = $this->as($this->a)->putJson('/api/tags/tk-a-reading', ['is_public' => true]);
        $response->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertFalse(Tag::findOrFail('tk-a-reading')->is_public, 'unchanged');
    }

    // ---- a name the caller can see is still refused ----

    #[Test]
    public function test_the_callers_own_personal_tag_still_blocks_its_name(): void
    {
        $this->tag('tk-b-mine', 'Mine', $this->b, false);
        $this->tag('tk-b-other', 'Other', $this->b, false);

        $this->as($this->b)->postJson('/api/tags', ['name' => 'Mine'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($this->b)->putJson('/api/tags/tk-b-other', ['name' => 'Mine'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame('Other', Tag::findOrFail('tk-b-other')->name);
    }

    #[Test]
    public function test_a_partition_tag_still_blocks_its_name_for_partition_tags(): void
    {
        $this->tag('tk-a-team', 'Team', $this->a, true);
        $this->tag('tk-b-squad', 'Squad', $this->b, false);

        $this->as($this->b)->postJson('/api/tags', ['name' => 'Team', 'is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($this->b)->putJson('/api/tags/tk-b-squad', ['name' => 'Team', 'is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(['Squad', false], [Tag::findOrFail('tk-b-squad')->name, Tag::findOrFail('tk-b-squad')->is_public]);

        // a personal tag of the name is B's own business: both exist
        $this->as($this->b)->postJson('/api/tags', ['name' => 'Team'])->assertStatus(201);
        // ... but it cannot become a second partition tag "Team"
        $mine = (string) DB::table('tags')->where('name', 'Team')->where('created_by', $this->b->record_id)->value('record_id');
        $this->as($this->b)->putJson("/api/tags/{$mine}", ['is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    #[Test]
    public function test_a_system_tag_still_blocks_its_name_for_partition_tags(): void
    {
        $this->tag('tk-sys-official', 'Official', $this->sys, true, true);

        $this->as($this->b)->postJson('/api/tags', ['name' => 'Official', 'is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($this->b)->postJson('/api/tags', ['name' => 'Official'])->assertStatus(201); // personal: B's own name space
        $mine = (string) DB::table('tags')->where('name', 'Official')->where('created_by', $this->b->record_id)->value('record_id');
        $this->as($this->b)->putJson("/api/tags/{$mine}", ['name' => 'Official', 'is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    /** Admins and system users: the same name rule (they see every tag, so nothing is told them). */
    #[Test]
    public function test_admin_and_system_user_writes_follow_the_same_rule(): void
    {
        $this->tag('tk-a-plan', 'Plan', $this->a, true);
        $this->tag('tk-a-draft', 'Draft', $this->a, false);
        $this->tag('tk-sys-label', 'Label', $this->sys, true, true);

        $this->as($this->admin)->postJson('/api/tags', ['name' => 'Plan', 'is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($this->admin)->putJson('/api/tags/tk-a-draft', ['name' => 'Plan', 'is_public' => true])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as($this->sys, self::P)->putJson('/api/tags/tk-sys-label', ['name' => 'Plan'])->assertStatus(422)->assertJsonValidationErrors('name');

        // the partition tag's creator and the partition's admins rename it; another member does not
        $this->as($this->b)->putJson('/api/tags/tk-a-plan', ['name' => 'Plan B'])->assertStatus(403);
        $this->as($this->admin)->putJson('/api/tags/tk-a-plan', ['name' => 'Plan A'])->assertStatus(200);
        $this->as($this->a)->putJson('/api/tags/tk-a-plan', ['name' => 'Plan 1'])->assertStatus(200);
        $this->assertSame('Plan 1', Tag::findOrFail('tk-a-plan')->name);
    }

    // ---- the database holds the rule ----

    #[Test]
    public function test_the_unique_index_scopes_names_by_kind(): void
    {
        $this->tag('tk-a-n', 'Same', $this->a, false);
        $this->tag('tk-b-n', 'Same', $this->b, false);    // another member's personal tag: no conflict
        $this->tag('tk-a-np', 'Same', $this->a, true);    // the partition's name space: no conflict
        $this->assertSame(3, DB::table('tags')->where('name', 'Same')->count());

        foreach ([
            'a second partition tag' => ['tk-b-np', $this->b, true, false],
            'a system tag of a partition tag\'s name' => ['tk-sys-n', $this->sys, true, true],
            'a second personal tag of one member' => ['tk-a-n2', $this->a, false, false],
        ] as $case => [$id, $owner, $public, $system]) {
            try {
                $this->tag($id, 'Same', $owner, $public, $system);
                $this->fail("{$case}: stored");
            } catch (UniqueConstraintViolationException) {
                // refused by unique(partition_id, name, name_scope)
            }
        }
        $this->assertSame(3, DB::table('tags')->where('name', 'Same')->count());
    }

    /** A create that passes validation (a race) but meets the index: 422 on name, never the 500 "Failed to create item". */
    #[Test]
    public function test_a_create_that_meets_the_index_answers_422(): void
    {
        $this->tag('tk-a-race', 'Race', $this->a, true);
        $this->app->bind(StoreTagRequest::class, StoreTagRequestWithoutNameRule::class);

        $response = $this->as($this->b)->postJson('/api/tags', ['name' => 'Race', 'is_public' => true]);

        $response->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame(1, DB::table('tags')->where('name', 'Race')->count());
    }

    /** An update that passes validation (a race) but meets the index: 422 on name, never the 500 "Failed to update item". */
    #[Test]
    public function test_an_update_that_meets_the_index_answers_422(): void
    {
        $this->tag('tk-a-race', 'Race', $this->a, true);
        $this->tag('tk-b-slow', 'Slow', $this->b, true);
        $this->app->bind(UpdateTagRequest::class, UpdateTagRequestWithoutNameRule::class);

        $response = $this->as($this->b)->putJson('/api/tags/tk-b-slow', ['name' => 'Race']);

        $response->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertSame('Slow', Tag::findOrFail('tk-b-slow')->name);
    }

    // ---- helpers ----

    private function user(string $id, string $username): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => $id, 'partition_id' => self::P, 'username' => $username, 'email' => "{$username}@example.com",
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach(self::P);

        return $user;
    }

    private function as(IdentityUser $user, ?string $partition = null)
    {
        $this->forgetGuards();

        return $this->authenticateAs($user, $partition);
    }

    /** A tag stored as it is (no request): the database's own rule applies. */
    private function tag(string $id, string $name, IdentityUser $owner, bool $public, bool $system = false): void
    {
        DB::table('tags')->insert([
            'record_id' => $id, 'name' => $name, 'partition_id' => self::P, 'created_by' => $owner->record_id,
            'is_public' => $public, 'is_system' => $system, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

/** StoreTagRequest without its name rule: a create racing another past validation. */
final class StoreTagRequestWithoutNameRule extends StoreTagRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:100']] + parent::rules();
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [];
    }
}

/** UpdateTagRequest without its name rule: an update racing another past validation. */
final class UpdateTagRequestWithoutNameRule extends UpdateTagRequest
{
    public function rules(): array
    {
        return ['name' => ['sometimes', 'string', 'max:100']] + parent::rules();
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [];
    }
}
