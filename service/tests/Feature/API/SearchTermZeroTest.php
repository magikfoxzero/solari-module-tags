<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A search for "0" is a search, not a missing term.
 *
 * Found by the CRUD harness in deep mode (TagsCrudPropertyTest, verify-all 2026-12-01, FINALIZE):
 * GET /api/tags/search?q=0 answered 400 "Search term is required". The generic mini-app search
 * (core MiniAppControllerTrait::searchWithPlugin) and the custom searches that copy it (news,
 * private-messages, inventory-objects, ...) test the term with empty(), which is true for the
 * string "0". A tag, a note or a person named "Release 0" or "0" cannot be found by that digit.
 *
 * Open (reported 2026-12-01 to the coordinator: product code in core and several modules): pinned
 * incomplete while the term "0" is refused. When it is searched, delete the markTestIncomplete()
 * branch so that a regression fails.
 */
class SearchTermZeroTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create([
            'record_id' => 'partition-zero-01', 'name' => 'Zero', 'description' => 'search term 0',
        ]);
        $this->user = IdentityUser::create([
            'record_id' => 'user-zero-01', 'partition_id' => $this->partition->record_id, 'username' => 'zerouser',
            'email' => 'zero@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->partitions()->attach($this->partition->record_id);
        $read = Permission::create([
            'record_id' => 'perm-zero-tags-read', 'name' => 'tags.read', 'permission_type' => 'Read',
            'entity_type' => 'Tag', 'partition_id' => $this->partition->record_id, 'plugin_id' => 'tags-mini-app',
        ]);
        $group = Group::create([
            'record_id' => 'group-zero-users', 'name' => 'Zero users', 'partition_id' => $this->partition->record_id, 'is_active' => true,
        ]);
        $group->assignPermission($read->record_id);
        $group->addUser($this->user->record_id);

        foreach (['tag-zero-release' => 'Release 0', 'tag-zero-other' => 'Other'] as $id => $name) {
            Tag::create([
                'record_id' => $id, 'partition_id' => $this->partition->record_id, 'name' => $name,
                'is_public' => true, 'created_by' => $this->user->record_id,
            ]);
        }
    }

    #[Test]
    public function test_a_blank_search_is_still_refused(): void
    {
        $this->authenticateAs($this->user, $this->partition->record_id)
            ->getJson('/api/tags/search?q=')
            ->assertStatus(400);
    }

    #[Test]
    public function test_a_search_for_another_digit_is_served_and_leaves_the_tag_out(): void
    {
        $response = $this->authenticateAs($this->user, $this->partition->record_id)->getJson('/api/tags/search?q=1');

        $response->assertStatus(200);
        $this->assertStringNotContainsString('tag-zero-release', (string) $response->getContent());
    }

    #[Test]
    public function test_a_search_for_zero_finds_the_tag_named_with_it(): void
    {
        $response = $this->authenticateAs($this->user, $this->partition->record_id)->getJson('/api/tags/search?q=0');

        if ($response->status() === 400 && str_contains((string) $response->getContent(), 'Search term is required')) {
            $this->markTestIncomplete('open, reported 2026-12-01: GET /api/tags/search?q=0 answers 400 "Search term is required" '
                .'(empty() is true for "0" in MiniAppControllerTrait::searchWithPlugin and the searches that copy it)');
        }
        $response->assertStatus(200);
        $content = (string) $response->getContent();
        $this->assertStringContainsString('tag-zero-release', $content);
        $this->assertStringNotContainsString('tag-zero-other', $content);
    }
}
