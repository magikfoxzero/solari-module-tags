<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TagMembers;
use Tests\TestCase;

/**
 * What the tag requests and the controller's system-tag gate answer (MUT8-KNOW, wave 8):
 *
 *  - a tag may be created with a null colour, and updated without sending its name (the rules say
 *    "nullable" and "sometimes");
 *  - a kind change alone (is_public, no name) is checked against the names of the new kind, only
 *    when that is what is sent, and never on top of an invalid is_public; an unknown id answers 404
 *    not a validation error;
 *  - the system-tag refusal (403, "only a system administrator") is given to the one who could
 *    otherwise change the tag (its owner), not to a member with no access to it, and an unknown id
 *    is 404 for update and delete.
 */
class TagsRequestsAndGatesTest extends TestCase
{
    use RefreshDatabase;
    use TagMembers;

    #[Test]
    public function test_a_tag_can_be_created_without_a_colour(): void
    {
        ['a' => $a] = $this->members(['a']);

        $response = $this->as($a)->postJson('/api/tags', ['name' => 'Plain', 'color' => null]);

        $response->assertCreated();
        $this->assertNull($response->json('result.tag.color'));
    }

    #[Test]
    public function test_a_tag_can_be_updated_without_its_name(): void
    {
        ['a' => $a] = $this->members(['a']);
        $id = $this->tagBy($a, ['name' => 'Keep']);

        $this->as($a)->putJson("/api/tags/{$id}", ['description' => 'only this'])->assertOk();

        $stored = Tag::findOrFail($id);
        $this->assertSame(['Keep', 'only this'], [$stored->name, $stored->description]);
    }

    #[Test]
    public function test_making_a_tag_partition_wide_is_refused_when_the_partition_has_that_name(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tagBy($b, ['name' => 'Shared name', 'is_public' => true]);
        $mine = $this->tagBy($a, ['name' => 'Shared name']);

        $this->as($a)->putJson("/api/tags/{$mine}", ['is_public' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['name' => Tag::NAME_TAKEN]);
        $this->assertFalse(Tag::findOrFail($mine)->is_public);
    }

    #[Test]
    public function test_a_kind_change_to_a_name_that_is_free_is_accepted_and_the_new_kind_is_what_is_checked(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tagBy($b, ['name' => 'Taken here', 'is_public' => true]);
        $shared = $this->tagBy($a, ['name' => 'Free name', 'is_public' => true]);

        // a partition tag made personal: its name is now in a's own name space, where nothing holds it
        $this->as($a)->putJson("/api/tags/{$shared}", ['is_public' => false])->assertOk();
        $this->assertFalse(Tag::findOrFail($shared)->is_public);
        // and back: partition-wide again, the name still free there
        $this->as($a)->putJson("/api/tags/{$shared}", ['is_public' => true])->assertOk();
    }

    #[Test]
    public function test_an_invalid_kind_is_one_error_on_is_public_alone(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tagBy($b, ['name' => 'Shared name', 'is_public' => true]);
        $mine = $this->tagBy($a, ['name' => 'Shared name']);

        $response = $this->as($a)->putJson("/api/tags/{$mine}", ['is_public' => 'yes']);

        $response->assertStatus(422)->assertJsonValidationErrors('is_public');
        $this->assertArrayNotHasKey('name', $response->json('errors') ?? []);
    }

    #[Test]
    public function test_updating_a_tag_that_does_not_exist_is_404_even_with_a_kind(): void
    {
        ['a' => $a] = $this->members(['a']);
        $unknown = (string) Str::uuid();

        $this->as($a)->putJson("/api/tags/{$unknown}", ['is_public' => true])->assertNotFound();
        $this->as($a)->putJson("/api/tags/{$unknown}", ['description' => 'x'])->assertNotFound();
        $this->as($a)->deleteJson("/api/tags/{$unknown}")->assertNotFound();
    }

    #[Test]
    public function test_the_system_tag_refusal_is_for_its_owner_and_not_for_a_member_with_no_access(): void
    {
        ['owner' => $owner, 'other' => $other] = $this->members(['owner', 'other']);
        $tag = new Tag(['name' => 'Official']);
        $tag->record_id = (string) Str::uuid();
        $tag->partition_id = $this->partition;
        $tag->created_by = $owner->record_id;
        $tag->is_system = true;
        $tag->save();

        // the owner could change it but for it being a system tag: told so
        foreach (['putJson' => ['name' => 'Renamed'], 'deleteJson' => []] as $method => $body) {
            $response = $this->as($owner)->{$method}("/api/tags/{$tag->record_id}", $body);
            $response->assertForbidden();
            $keys = array_keys($response->json());
            sort($keys);
            $this->assertSame(['code', 'result', 'value'], $keys, $method.': the plain error body, no renderer extras');
            $this->assertStringContainsString('only a system administrator', (string) $response->json('result'), $method);
        }
        // a member with no access to it is refused as for any tag, without being told what it is
        foreach (['putJson' => ['name' => 'Renamed'], 'deleteJson' => []] as $method => $body) {
            $response = $this->as($other)->{$method}("/api/tags/{$tag->record_id}", $body);
            $response->assertForbidden();
            $this->assertStringNotContainsString('system', (string) $response->json('result'), $method);
        }
    }
}
