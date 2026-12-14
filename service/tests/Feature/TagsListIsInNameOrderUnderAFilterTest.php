<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\TagsPlugin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TagMembers;
use Tests\TestCase;

/**
 * A list of tags narrowed by a column filter (`?category=`, `?is_public=`: MiniAppBase::getDataQuery())
 * is in name order too (TagsPlugin::getTagsQuery()'s orderBy('name'); MUT8-KNOW, wave 8). An
 * unfiltered list reads the partition's rows by the (partition_id, name) index, in name order
 * whatever the query asks; a filter on another indexed column reads them by that index instead, in
 * the order they were stored, so only the query's own order puts them by name.
 */
class TagsListIsInNameOrderUnderAFilterTest extends TestCase
{
    use RefreshDatabase;
    use TagMembers;

    #[Test]
    public function testAListNarrowedByAColumnFilterIsInNameOrder(): void
    {
        ['a' => $a] = $this->members(['a']);
        // stored in the opposite order of their names, by ids that sort the other way too
        $this->tag($a, 'Zed', '00000000-0000-4000-8000-000000000001');
        $this->tag($a, 'Mid', '88888888-0000-4000-8000-000000000002');
        $this->tag($a, 'Alpha', 'ffffffff-0000-4000-8000-000000000003');
        $this->tag($a, 'Beta', 'eeeeeeee-0000-4000-8000-000000000004', 'Home', false);

        $byCategory = (new TagsPlugin)->getTagsQuery($a, ['category' => 'Work'])->get();
        $this->assertSame(['Alpha', 'Mid', 'Zed'], $byCategory->pluck('name')->all());

        $byKind = (new TagsPlugin)->getTagsQuery($a, ['is_public' => true])->get();
        $this->assertSame(['Alpha', 'Mid', 'Zed'], $byKind->pluck('name')->all());
    }

    private function tag(IdentityUser $owner, string $name, string $id, string $category = 'Work', bool $public = true): void
    {
        $tag = new Tag(['name' => $name, 'category' => $category, 'is_public' => $public]);
        $tag->record_id = $id;
        $tag->partition_id = $this->partition;
        $tag->created_by = $owner->record_id;
        $tag->save();
    }
}
