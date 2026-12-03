<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A tag's usage_count against the records tagged with it (TIER3, wave E; coverage/tags.md TAG-03).
 *
 * The SPA shows usage_count on the tag list and as the detail page's popularity ("New", "Used",
 * "Popular": TagsPage, TagDetailPage), and the statistics route sums it, but nothing keeps it: a
 * record is tagged by a `tagged_with` row in entity_relationships (core's HasTags::attachTag(),
 * reference materials' tag_ids, notes, blocknotes, any module's relationship routes), and no code
 * counts those rows into the column. TagsPlugin::incrementUsageCount() / decrementUsageCount() have
 * no caller. It is not client-writable either: Store/UpdateTagRequest have no usage_count rule, so
 * a body's value never reaches the plugin (the CRUD harness injects 999 on every write: TAG-02).
 * Every tag shows 0. What counts as a use (live links only? links from deleted records? per
 * partition?) and whether to store or compute it are the owner's to decide, so this stays pinned,
 * as folders' item_count (FolderItemCountTest). When the count follows the links, delete the
 * markTestIncomplete() branch so that a regression fails.
 */
class TagUsageCountTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'partition-tag-usage';

    #[Test]
    public function test_usage_count_is_the_number_of_records_tagged_with_the_tag(): void
    {
        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'Tag usage', 'is_active' => true]);
        $user = IdentityUser::create([
            'record_id' => 'user-tag-usage', 'partition_id' => self::PARTITION, 'username' => 'tagusage',
            'email' => 'tag-usage@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->setSystemUser(true);
        $api = fn () => $this->authenticateAs($user, self::PARTITION);

        // a client cannot set the count, on create or update
        $created = $api()->postJson('/api/tags', ['name' => 'Evidence', 'usage_count' => 999])->assertCreated();
        $tagId = (string) $created->json('result.tag.record_id');
        $this->assertSame(0, Tag::findOrFail($tagId)->usage_count, 'a create body does not set usage_count');
        $api()->putJson("/api/tags/{$tagId}", ['description' => 'seen', 'usage_count' => 5])->assertOk();
        $this->assertSame(0, Tag::findOrFail($tagId)->usage_count, 'an update body does not set usage_count');

        // two records tagged with it, as other modules link them (one link removed again)
        foreach (['note-usage-1', 'note-usage-2', 'note-usage-3'] as $noteId) {
            EntityRelationship::create([
                'source_type' => 'note', 'source_id' => $noteId, 'target_type' => 'tag', 'target_id' => $tagId,
                'relationship_type' => 'tagged_with', 'partition_id' => self::PARTITION, 'created_by' => $user->record_id,
            ]);
        }
        EntityRelationship::where('source_id', 'note-usage-3')->firstOrFail()->delete();
        $uses = EntityRelationship::where('target_type', 'tag')->where('target_id', $tagId)
            ->where('relationship_type', 'tagged_with')->count();

        $shown = $api()->getJson("/api/tags/{$tagId}")->assertOk()->json('result.tag.usage_count');

        $this->assertSame(2, $uses, 'two live tagged_with links');
        $this->assertIsInt($shown);
        $this->assertGreaterThanOrEqual(0, $shown, 'never negative');
        if ($shown !== $uses) {
            $this->markTestIncomplete('TAG-03 (open, reported 2026-12-02 by TIER3): usage_count is '.var_export($shown, true)
                .' for a tag on '.$uses.' records: nothing maintains it (no caller of incrementUsageCount() / '
                .'decrementUsageCount(), not request input), so every tag shows 0 uses and "New". The owner decides what '
                .'a use is and whether the count is stored.');
        }
        $this->assertSame($uses, $shown);
    }
}
