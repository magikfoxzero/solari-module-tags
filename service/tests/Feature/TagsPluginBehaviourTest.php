<?php

namespace Tests\Feature;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NewSolari\Core\Entity\Models\EntityRelationship;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\TagsPlugin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TagMembers;
use Tests\TestCase;

/**
 * What TagsPlugin does beyond its permission rules (MUT8-KNOW, wave 8): the search covers name,
 * description, category, colour and icon by the middle of the field; a list is ordered by name and
 * carries each tag's uses; a create that fails is logged and a refusal is not; the plugin names
 * the unique name index whichever way a database words it; the CSV carries every column; the
 * statistics count by kind, with their exact defaults and limits.
 */
class TagsPluginBehaviourTest extends TestCase
{
    use RefreshDatabase;
    use TagMembers;

    private int $links = 0;

    // ---- search ----

    #[Test]
    public function test_the_search_finds_a_term_in_the_middle_of_each_searched_field(): void
    {
        ['a' => $a] = $this->members(['a']);
        foreach (['name', 'description', 'category', 'color', 'icon'] as $field) {
            $this->tag($a, ['name' => 'plain '.$field, $field => 'xx-needle-yy']);
        }
        $this->tag($a, ['name' => 'unrelated']);

        $found = (new TagsPlugin)->getTagsQuery($a);
        (new TagsPlugin)->applySearchFilter($found, 'needle');
        $names = $found->pluck('name')->all();

        sort($names);
        // the tag whose NAME holds the term is named by it: its own name is 'xx-needle-yy'
        $this->assertSame(['plain category', 'plain color', 'plain description', 'plain icon', 'xx-needle-yy'], $names);
    }

    // ---- the list ----

    #[Test]
    public function test_the_list_is_in_name_order_and_carries_each_tags_uses_with_the_row(): void
    {
        ['a' => $a] = $this->members(['a']);
        // stored in the opposite order of their names, by ids that sort the other way too
        $zed = $this->tag($a, ['name' => 'Zed', 'record_id' => '00000000-0000-4000-8000-000000000001']);
        $alpha = $this->tag($a, ['name' => 'Alpha', 'record_id' => 'ffffffff-0000-4000-8000-000000000002']);
        $this->link($zed->record_id, $a);
        $this->link($zed->record_id, $a);

        $query = (new TagsPlugin)->getTagsQuery($a);
        $rows = $query->get();

        $this->assertSame(['Alpha', 'Zed'], $rows->pluck('name')->all());
        $this->assertSame(0, (int) $rows[0]->getAttributes()['usage_count'], 'loaded with the row');
        $this->assertSame(2, (int) $rows[1]->getAttributes()['usage_count'], 'loaded with the row');
        $this->assertSame($alpha->record_id, $rows[0]->record_id);
    }

    #[Test]
    public function test_a_usage_count_loaded_with_the_row_is_the_tags_count(): void
    {
        ['a' => $a] = $this->members(['a']);
        $tag = $this->tag($a, ['name' => 'Counted']);
        $tag->setRawAttributes($tag->getAttributes() + ['usage_count' => 7]);

        $this->assertSame(7, $tag->usage_count, 'a count loaded as an integer is used as it is');

        $tag->setRawAttributes(['usage_count' => '5'] + $tag->getAttributes());
        $this->assertSame(5, $tag->usage_count, 'a count loaded as text (MySQL) too');
    }

    #[Test]
    public function test_the_usage_count_scope_adds_the_count_column_and_counts_live_uses_of_the_partition(): void
    {
        ['a' => $a] = $this->members(['a']);
        $tag = $this->tag($a, ['name' => 'Used']);
        $this->link($tag->record_id, $a);

        $row = Tag::query()->withUsageCount()->whereKey($tag->record_id)->firstOrFail();

        $this->assertSame(1, (int) $row->getAttributes()['usage_count']);
    }

    #[Test]
    public function test_the_kind_of_a_name_space_is_the_shared_one_for_system_and_partition_tags(): void
    {
        $this->assertSame('', Tag::nameScopeFor(true, false, 'user-1'));
        $this->assertSame('', Tag::nameScopeFor(false, true, 'user-1'));
        $this->assertSame('user-1', Tag::nameScopeFor(false, false, 'user-1'));
    }

    // ---- creating ----

    #[Test]
    public function test_a_created_tag_has_a_string_uuid_the_callers_partition_and_the_caller_as_creator(): void
    {
        ['a' => $a] = $this->members(['a']);

        $tag = (new TagsPlugin)->createTagWithRelations(['name' => 'Fresh', 'source_plugin' => 'notes', 'source_record_id' => 'n-1'], $a);

        $this->assertIsString($tag->record_id);
        $this->assertTrue(Str::isUuid($tag->record_id));
        $this->assertSame($this->partition, $tag->partition_id);
        $this->assertSame($a->record_id, $tag->created_by);
        $this->assertSame(['notes', 'n-1'], [$tag->source_plugin, $tag->source_record_id]);
        $this->assertSame($this->partition, DB::table('tags')->where('record_id', $tag->record_id)->value('partition_id'));
        $this->assertSame($a->record_id, DB::table('tags')->where('record_id', $tag->record_id)->value('created_by'));
    }

    #[Test]
    public function test_a_create_that_fails_is_logged_with_its_reason_and_the_caller_and_thrown_again(): void
    {
        ['a' => $a] = $this->members(['a']);
        Tag::creating(static function (): never {
            throw new \RuntimeException('disk gone');
        });
        $logged = [];
        Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
            $logged[] = [$message, $context];
        });
        Log::shouldReceive('warning', 'info', 'debug', 'notice')->andReturnNull();

        try {
            (new TagsPlugin)->createTagWithRelations(['name' => 'Refused'], $a);
            $this->fail('the create should fail');
        } catch (\Exception $e) {
            $this->assertNotInstanceOf(ValidationException::class, $e);
        }

        $failures = array_values(array_filter($logged, fn (array $l): bool => $l[0] === 'Failed to create tag'));
        $this->assertCount(1, $failures);
        $this->assertSame(['error' => 'disk gone', 'user_id' => $a->record_id], $failures[0][1]);
    }

    #[Test]
    public function test_a_refused_name_is_not_logged_as_a_failure(): void
    {
        ['a' => $a] = $this->members(['a']);
        $this->tag($a, ['name' => 'Twice']);
        $failed = false;
        Log::shouldReceive('error')->andReturnUsing(function (string $message) use (&$failed): void {
            $failed = $failed || $message === 'Failed to create tag';
        });
        Log::shouldReceive('warning', 'info', 'debug', 'notice')->andReturnNull();

        try {
            (new TagsPlugin)->createTagWithRelations(['name' => 'Twice'], $a);
            $this->fail('the name is taken');
        } catch (ValidationException $e) {
            $this->assertSame(['name' => [Tag::NAME_TAKEN]], $e->errors());
        }

        $this->assertFalse($failed, 'a refusal is no failure');
    }

    #[Test]
    public function test_the_unique_name_index_is_named_whichever_way_a_database_words_it(): void
    {
        $name = new \ReflectionMethod(TagsPlugin::class, 'nameTakenOr');
        foreach (['name_scope', 'tags_name_partition_id_unique', 'tags.name,'] as $marker) {
            $violation = new UniqueConstraintViolationException('testing', 'insert into tags', [], new \Exception("Duplicate entry for key {$marker} x"));

            $answer = $name->invoke(null, $violation);

            $this->assertInstanceOf(ValidationException::class, $answer, $marker);
            $this->assertSame(['name' => [Tag::NAME_TAKEN]], $answer->errors(), $marker);
        }
        $other = new UniqueConstraintViolationException('testing', 'insert into tags', [], new \Exception('Duplicate entry for key PRIMARY'));
        $this->assertSame($other, $name->invoke(null, $other), 'another unique violation is returned as it was');
    }

    // ---- export ----

    #[Test]
    public function test_the_csv_export_carries_every_column_and_says_its_format(): void
    {
        $this->members(['a']);
        $sys = $this->systemUser();
        $tag = $this->tag($sys, ['name' => 'Full', 'description' => 'Desc', 'color' => '#ff0000', 'icon' => 'star', 'category' => 'Cat', 'is_public' => true]);
        $this->link($tag->record_id, $sys);

        $export = (new TagsPlugin)->exportTags($sys, [], 'csv');

        $this->assertSame('csv', $export['format']);
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', '\\'), array_values(array_filter(preg_split('/\r?\n/', (string) $export['data']))));
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame(['Full', 'Desc', '#ff0000', 'star', 'Cat', 'Partition', '1'], [
            $row['Name'], $row['Description'], $row['Color'], $row['Icon'], $row['Category'], $row['Kind'], $row['Usage Count'],
        ]);
        $this->assertSame($tag->record_id, $row['ID']);
        $this->assertNotSame('', $row['Created At']);
        $this->assertNotSame('', $row['Updated At']);
        $this->assertSame('json', (new TagsPlugin)->exportTags($sys, [], 'json')['format']);
    }

    #[Test]
    public function test_an_export_needs_the_export_permission_and_a_known_format(): void
    {
        $this->members(['a']);
        $bare = IdentityUser::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition, 'username' => 'bare'.Str::random(6),
            'email' => Str::random(8).'@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $bare->partitions()->attach($this->partition);

        try {
            (new TagsPlugin)->exportTags($bare, [], 'json');
            $this->fail('no export permission');
        } catch (\Exception $e) {
            $this->assertSame('Permission denied: cannot export tags data', $e->getMessage());
        }
        try {
            (new TagsPlugin)->exportTags($this->systemUser(), [], 'xml');
            $this->fail('unknown format');
        } catch (\Exception $e) {
            $this->assertSame('Unsupported export format: xml', $e->getMessage());
        }
    }

    // ---- statistics ----

    #[Test]
    public function test_the_statistics_of_nobody_s_tags_are_all_zero(): void
    {
        ['a' => $a] = $this->members(['a']);

        $stats = (new TagsPlugin)->getStatistics($a);

        $this->assertSame(0, $stats['total_tags']);
        $this->assertSame(0, $stats['system_tags']);
        $this->assertSame(0, $stats['partition_tags']);
        $this->assertSame(0, $stats['personal_tags']);
        $this->assertSame(0, $stats['user_tags']);
        $this->assertSame([], $stats['by_category']);
        $this->assertSame(0, $stats['total_usage']);
        $this->assertSame([], $stats['most_used_tags']);
    }

    #[Test]
    public function test_the_statistics_count_by_kind_category_and_use(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $sys = $this->systemUser();
        $system = $this->tag($sys, ['name' => 'Official', 'category' => 'c1'], system: true);
        $shared = $this->tag($a, ['name' => 'Shared', 'category' => 'c1', 'is_public' => true]);
        $mine = $this->tag($a, ['name' => 'Mine', 'category' => 'c2']);
        $this->tag($b, ['name' => 'Bs private', 'category' => 'c2']); // not a's to see
        $this->link($shared->record_id, $a);
        $this->link($shared->record_id, $a);
        $this->link($mine->record_id, $a);

        $stats = (new TagsPlugin)->getStatistics($a);

        $this->assertSame(3, $stats['total_tags']);
        $this->assertSame(1, $stats['system_tags']);
        $this->assertSame(1, $stats['partition_tags']);
        $this->assertSame(1, $stats['personal_tags']);
        $this->assertSame(2, $stats['user_tags'], 'every tag that is not a system one');
        $this->assertEquals(['c1' => 2, 'c2' => 1], $stats['by_category']);
        $this->assertSame(3, $stats['total_usage']);
        $this->assertSame(['Shared', 'Mine', 'Official'], array_column($stats['most_used_tags'], 'name'));
        $this->assertSame($system->record_id, $stats['most_used_tags'][2]['record_id']);
    }

    #[Test]
    public function test_the_most_used_tags_are_the_ten_most_used_as_a_list(): void
    {
        ['a' => $a] = $this->members(['a']);
        // eleven tags, the one named last (Tag 11) is the most used: its place in a name-ordered
        // collection is not 0, so a list that kept the original keys would not start at 0
        for ($i = 1; $i <= 11; $i++) {
            $tag = $this->tag($a, ['name' => sprintf('Tag %02d', $i)]);
            if ($i === 11) {
                $this->link($tag->record_id, $a);
            }
        }

        $top = (new TagsPlugin)->getStatistics($a)['most_used_tags'];

        $this->assertCount(10, $top);
        $this->assertSame(range(0, 9), array_keys($top));
        $this->assertSame('Tag 11', $top[0]['name']);
        $this->assertSame('Tag 01', $top[1]['name'], 'the unused ones in name order');
    }

    // ---- helpers ----

    /** @param array<string, mixed> $fields */
    private function tag(IdentityUser $owner, array $fields, bool $system = false): Tag
    {
        $tag = new Tag($fields + ['is_public' => false]);
        $tag->record_id = $fields['record_id'] ?? (string) Str::uuid();
        $tag->partition_id = $this->partition;
        $tag->created_by = $owner->record_id;
        if ($system) {
            $tag->is_system = true;
        }
        $tag->save();

        return $tag->refresh();
    }

    private function link(string $tagId, IdentityUser $by): void
    {
        $this->links++;
        EntityRelationship::create([
            'source_type' => 'note', 'source_id' => 'rec-'.$this->links.'-'.Str::random(4), 'target_type' => 'tag', 'target_id' => $tagId,
            'relationship_type' => 'tagged_with', 'partition_id' => $this->partition, 'created_by' => $by->record_id,
        ]);
    }
}
