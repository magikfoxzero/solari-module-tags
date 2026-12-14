<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TagMembers;
use Tests\TestCase;

/**
 * A tag's name is checked for uniqueness where the tag will be (TAG-08, TAGKIND-7; MUT8-KNOW,
 * wave 8): a new tag in the partition it is stored in - the request's, which for a system user may
 * be another than their home (StoreTagRequest::rules(), MiniAppBase::storedPartition()) - and a tag
 * renamed while it changes kind under its new name only: its old name being taken in the new name
 * space is no reason to refuse it (UpdateTagRequest::after() checks the stored name only when no
 * name is sent).
 */
class TagNameIsCheckedWhereTheTagWillBeTest extends TestCase
{
    use RefreshDatabase;
    use TagMembers;

    #[Test]
    public function testASystemUsersNewTagIsCheckedInThePartitionItIsStoredIn(): void
    {
        ['a' => $a] = $this->members(['a']);
        $home = $this->partition;
        $other = $home.'-other';
        IdentityPartition::create(['record_id' => $other, 'name' => 'Other tags']);
        $system = $this->systemUser();
        $system->partitions()->attach($other);
        $this->tagBy($a, ['name' => 'Shared', 'is_public' => true]);

        // taken in the system user's home partition only: free in the partition named
        $this->forgetGuards();
        $made = $this->authenticateAs($system, $other)->postJson('/api/tags', ['name' => 'Shared', 'is_public' => true]);

        $made->assertCreated();
        $stored = Tag::withoutGlobalScopes()->where('name', 'Shared')->orderBy('partition_id')->pluck('partition_id')->all();
        $this->assertSame([$home, $other], $stored);

        // taken in the partition named: refused on name, nothing stored
        $this->forgetGuards();
        $again = $this->authenticateAs($system, $other)->postJson('/api/tags', ['name' => 'Shared', 'is_public' => true]);

        $again->assertStatus(422);
        $this->assertArrayHasKey('name', (array) $again->json('errors'), (string) $again->getContent());
        $this->assertSame(2, Tag::withoutGlobalScopes()->where('name', 'Shared')->count());
    }

    #[Test]
    public function testARenameThatChangesTheKindIsCheckedUnderTheNewNameOnly(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tagBy($b, ['name' => 'Foo', 'is_public' => true]);
        $mine = $this->tagBy($a, ['name' => 'Foo', 'is_public' => false]);

        // made partition-wide under a free name: the old name, taken partition-wide, is no reason
        $this->forgetGuards();
        $response = $this->as($a)->putJson("/api/tags/{$mine}", ['name' => 'Bar', 'is_public' => true]);

        $response->assertOk();
        $tag = Tag::withoutGlobalScopes()->whereKey($mine)->firstOrFail();
        $this->assertSame('Bar', $tag->name);
        $this->assertTrue((bool) $tag->is_public);

        // made partition-wide under its own name, which is taken there: refused on name
        $back = $this->tagBy($a, ['name' => 'Foo', 'is_public' => false]);
        $this->forgetGuards();
        $refused = $this->as($a)->putJson("/api/tags/{$back}", ['is_public' => true]);

        $refused->assertStatus(422);
        $this->assertSame([Tag::NAME_TAKEN], $refused->json('errors.name'));
        $this->assertFalse((bool) Tag::withoutGlobalScopes()->whereKey($back)->value('is_public'));
    }
}
