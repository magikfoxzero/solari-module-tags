<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A tag's usage_count is the number of records tagged with it, counted when read (the owner's
 * answer W4-13, 2026-12-05; coverage/tags.md TAG-03). A use is a live `tagged_with` row of
 * entity_relationships aimed at the tag (target_type 'tag', as core's HasTags::attachTag() writes
 * it), stored in the tag's partition. Every route that answers a tag carries it: create, show,
 * update, list, search, export (JSON and CSV) and the statistics (total_usage, most_used_tags,
 * ranked by it). Nothing stores it: the column is gone (migration 2026_12_06_000900) and a body's
 * usage_count is ignored.
 *
 * Until then nothing kept the stored count: no code counted the links into the column (TIER3,
 * 2026-12-02: incrementUsageCount() / decrementUsageCount() had no caller), so every tag showed 0
 * uses ("New") whatever was tagged with it. On that code these tests fail (show: 0 for a tag on
 * two records). The generated version over both partitions and every link kind is
 * tests/Property/TagsUsageCountPropertyTest.php.
 */
class TagUsageCountTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'partition-tag-usage';

    private const OTHER = 'partition-tag-usage-other';

    private IdentityUser $user;

    private int $links = 0;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'Tag usage', 'is_active' => true]);
        IdentityPartition::create(['record_id' => self::OTHER, 'name' => 'Tag usage, other', 'is_active' => true]);
        $this->user = IdentityUser::create([
            'record_id' => 'user-tag-usage', 'partition_id' => self::PARTITION, 'username' => 'tagusage',
            'email' => 'tag-usage@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
    }

    #[Test]
    public function test_usage_count_is_the_tags_live_links_on_every_read_path(): void
    {
        $created = $this->api()->postJson('/api/tags', ['name' => 'Evidence', 'usage_count' => 999])->assertCreated();
        $this->assertSame(0, $created->json('result.tag.usage_count'), 'a new tag has no uses; a body does not set them');
        $used = (string) $created->json('result.tag.record_id');
        $unused = (string) $this->api()->postJson('/api/tags', ['name' => 'Archive'])->assertCreated()->json('result.tag.record_id');

        // two uses: records of two kinds tagged with it
        $this->link($used, ['source_type' => 'note']);
        $this->link($used, ['source_type' => 'reference_material']);
        // not uses: a removed link, a link stored in another partition, another kind of link to it,
        // a link whose target is not a tag, the tag as the source of a link
        $this->link($used, [])->delete();
        $this->link($used, ['partition_id' => self::OTHER]);
        $this->link($used, ['relationship_type' => 'related_to']);
        $this->link($used, ['target_type' => 'note']);
        $this->link('note-'.$this->links, ['source_type' => 'tag', 'source_id' => $used, 'target_type' => 'note']);
        $this->assertSame(2, EntityRelationship::where('target_type', 'tag')->where('target_id', $used)
            ->where('relationship_type', 'tagged_with')->where('partition_id', self::PARTITION)->count(), 'two live uses');

        $this->assertSame(2, $this->api()->getJson("/api/tags/{$used}")->assertOk()->json('result.tag.usage_count'), 'show');
        $this->assertSame(0, $this->api()->getJson("/api/tags/{$unused}")->assertOk()->json('result.tag.usage_count'), 'show, unused');
        $this->assertSame(['Archive' => 0, 'Evidence' => 2], $this->counts($this->api()->getJson('/api/tags')->assertOk()->json('result.tags')), 'list');
        $this->assertSame(['Evidence' => 2], $this->counts($this->api()->getJson('/api/tags/search?q=Evid')->assertOk()->json('result.tags')), 'search');
        $this->assertSame(['Archive' => 0, 'Evidence' => 2], $this->counts($this->api()->getJson('/api/tags/export?format=json')->assertOk()->json('result.export.data')), 'export, JSON');

        $csv = (string) $this->api()->getJson('/api/tags/export?format=csv')->assertOk()->json('result.export.data');
        $lines = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', '\\'), array_values(array_filter(explode("\n", $csv), fn (string $l) => trim($l) !== '')));
        $column = array_search('Usage Count', $lines[0], true);
        $this->assertIsInt($column, 'the CSV has a Usage Count column: '.$csv);
        $csvCounts = [];
        foreach (array_slice($lines, 1) as $line) {
            $csvCounts[$line[1]] = $line[$column];
        }
        ksort($csvCounts);
        $this->assertSame(['Archive' => '0', 'Evidence' => '2'], $csvCounts, 'export, CSV');

        $stats = $this->api()->getJson('/api/tags/stats')->assertOk()->json('result.statistics');
        $this->assertSame(2, $stats['total_usage'], 'statistics: total_usage');
        $this->assertSame(['Evidence', 'Archive'], array_column($stats['most_used_tags'], 'name'), 'statistics: most used first');
        $this->assertSame([2, 0], array_column($stats['most_used_tags'], 'usage_count'), 'statistics: most_used_tags');

        $updated = $this->api()->putJson("/api/tags/{$used}", ['description' => 'seen', 'usage_count' => 5])->assertOk();
        $this->assertSame(2, $updated->json('result.tag.usage_count'), 'update: the uses, not the body');
    }

    #[Test]
    public function test_the_count_follows_the_links_as_they_come_and_go(): void
    {
        $tag = (string) $this->api()->postJson('/api/tags', ['name' => 'Moving'])->assertCreated()->json('result.tag.record_id');
        $shown = fn (): mixed => $this->api()->getJson("/api/tags/{$tag}")->assertOk()->json('result.tag.usage_count');

        $first = $this->link($tag, []);
        $this->assertSame(1, $shown(), 'one record tagged');
        $second = $this->link($tag, ['source_type' => 'blocknote']);
        $this->assertSame(2, $shown(), 'two');
        $first->delete();
        $this->assertSame(1, $shown(), 'a link removed (soft-deleted) is no use');
        $second->delete();
        $this->assertSame(0, $shown(), 'none left: 0, never negative');
        EntityRelationship::withoutGlobalScope('notDeleted')->where('record_id', $first->record_id)->update(['deleted' => false]);
        $this->assertSame(1, $shown(), 'a link brought back counts again');
    }

    #[Test]
    public function test_most_used_tags_rank_by_uses_then_name(): void
    {
        foreach (['Delta' => 0, 'Bravo' => 1, 'Alpha' => 1, 'Charlie' => 3] as $name => $uses) {
            $id = (string) $this->api()->postJson('/api/tags', ['name' => $name])->assertCreated()->json('result.tag.record_id');
            for ($k = 0; $k < $uses; $k++) {
                $this->link($id, []);
            }
        }

        $stats = $this->api()->getJson('/api/tags/stats')->assertOk()->json('result.statistics');
        $this->assertSame(5, $stats['total_usage']);
        $this->assertSame(['Charlie', 'Alpha', 'Bravo', 'Delta'], array_column($stats['most_used_tags'], 'name'));
        $this->assertSame([3, 1, 1, 0], array_column($stats['most_used_tags'], 'usage_count'));
    }

    #[Test]
    public function test_the_stored_column_is_gone(): void
    {
        $this->assertFalse(Schema::hasColumn('tags', 'usage_count'), 'tags.usage_count: counted when read, not stored');
        $this->assertFalse(Schema::hasColumn('tags_archive', 'usage_count'), 'tags_archive.usage_count: a restore copies the archive back');
    }

    private function api(): static
    {
        return $this->authenticateAs($this->user, self::PARTITION);
    }

    /**
     * A link to $tagId as another module writes it (a note tagged with it), with $overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function link(string $tagId, array $overrides): EntityRelationship
    {
        $this->links++;

        return EntityRelationship::create(array_merge([
            'source_type' => 'note', 'source_id' => 'record-usage-'.$this->links, 'target_type' => 'tag', 'target_id' => $tagId,
            'relationship_type' => 'tagged_with', 'partition_id' => self::PARTITION, 'created_by' => $this->user->record_id,
        ], $overrides));
    }

    /**
     * name => usage_count of a list of tags, by name.
     *
     * @return array<string, mixed>
     */
    private function counts(mixed $tags): array
    {
        $this->assertIsArray($tags);
        $out = [];
        foreach ($tags as $tag) {
            $out[(string) $tag['name']] = $tag['usage_count'] ?? 'missing';
        }
        ksort($out);

        return $out;
    }
}
