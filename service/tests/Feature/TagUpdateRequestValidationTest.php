<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\Requests\UpdateTagRequest;
use PHPUnit\Framework\Attributes\Test;
use Tests\TagMembers;
use Tests\TestCase;

/**
 * UpdateTagRequest's own validation (MUT8-KNOW, wave 8), run on the request itself: the tags'
 * unique name index answers the same 422 when a write meets it (TagNameKindScopeTest), so over
 * HTTP the request's refusal and the index's cannot be told apart. The request must refuse by
 * itself, before any write: a kind change alone is checked against the names of its new kind; a
 * name sent is checked once; a tag that does not exist is nobody's validation error; the name is
 * optional.
 */
class TagUpdateRequestValidationTest extends TestCase
{
    use RefreshDatabase;
    use TagMembers;

    #[Test]
    public function test_the_name_is_optional(): void
    {
        ['a' => $a] = $this->members(['a']);
        $mine = $this->tag($a, 'Mine', false);

        $this->assertSame([], $this->errors($mine->record_id, ['description' => 'x']));
    }

    #[Test]
    public function test_a_kind_change_alone_is_refused_when_the_new_kind_holds_the_name(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tag($b, 'Shared name', true);
        $mine = $this->tag($a, 'Shared name', false);

        $this->assertSame(['name' => [Tag::NAME_TAKEN]], $this->errors($mine->record_id, ['is_public' => true]));
        $this->assertSame([], $this->errors($mine->record_id, ['is_public' => false]), 'its own kind: nothing new to refuse');
    }

    #[Test]
    public function test_the_kind_that_is_checked_is_the_one_sent_not_the_stored_one(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tag($b, 'Private name', false);        // b's personal tag: a's names are not b's
        $this->tag($a, 'Private name', true);         // a's partition tag
        $shared = $this->tag($a, 'Other', true);

        // a partition tag made personal: its name moves to a's personal space, where nothing holds it
        $this->assertSame([], $this->errors($shared->record_id, ['is_public' => false, 'name' => 'Private name']));
    }

    #[Test]
    public function test_a_name_and_kind_sent_together_are_checked_by_the_name_rule_not_by_the_stored_name(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tag($b, 'Shared name', true);
        $mine = $this->tag($a, 'Shared name', false);

        // the stored name would be taken in the shared space, but the sent one is free there
        $this->assertSame([], $this->errors($mine->record_id, ['name' => 'Fresh name', 'is_public' => true]));
    }
    #[Test]
    public function test_a_name_sent_is_refused_once_not_twice(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tag($b, 'Shared name', true);
        $mine = $this->tag($a, 'Shared name', false);

        $errors = $this->errors($mine->record_id, ['name' => 'Shared name', 'is_public' => true]);

        $this->assertSame(['name' => [Tag::NAME_TAKEN]], $errors);
    }

    #[Test]
    public function test_an_invalid_kind_is_the_only_error(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tag($b, 'Shared name', true);
        $mine = $this->tag($a, 'Shared name', false);

        $errors = $this->errors($mine->record_id, ['is_public' => 'yes']);

        $this->assertSame(['is_public'], array_keys($errors));

        // the same with a partition tag whose name its creator also has as a personal tag: the kind that failed is not guessed (boolean('abc') is false)
        $shared = $this->tag($a, 'Doubled', true);
        $this->tag($a, 'Doubled', false);
        $this->assertSame(['is_public'], array_keys($this->errors($shared->record_id, ['is_public' => 'abc'])));
    }

    #[Test]
    public function test_a_tag_that_does_not_exist_is_nobodys_validation_error(): void
    {
        $this->members(['a']);

        $this->assertSame([], $this->errors((string) Str::uuid(), ['is_public' => true]));
        $this->assertSame([], $this->errors((string) Str::uuid(), ['name' => 'Anything']));
    }

    #[Test]
    public function test_a_renamed_tag_may_keep_its_own_name_but_not_take_anothers_in_its_space(): void
    {
        ['a' => $a, 'b' => $b] = $this->members(['a', 'b']);
        $this->tag($b, 'Taken', true);
        $mine = $this->tag($a, 'Mine', true);

        $this->assertSame([], $this->errors($mine->record_id, ['name' => 'Mine']));
        $this->assertSame(['name' => [Tag::NAME_TAKEN]], $this->errors($mine->record_id, ['name' => 'Taken']));
    }

    // ---- helpers ----

    private function tag(\NewSolari\Identity\Models\IdentityUser $owner, string $name, bool $public): Tag
    {
        $tag = new Tag(['name' => $name, 'is_public' => $public]);
        $tag->record_id = (string) Str::uuid();
        $tag->partition_id = $this->partition;
        $tag->created_by = $owner->record_id;
        $tag->save();

        return $tag;
    }

    /**
     * The request's validation errors for a PUT of $input to /api/tags/{id}: field => messages.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(string $id, array $input): array
    {
        $request = UpdateTagRequest::create("/api/tags/{$id}", 'PUT', $input);
        $route = new Route('PUT', '/api/tags/{id}', static fn () => null);
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);

        $validator = Validator::make($request->all(), $request->rules());
        foreach ($request->after() as $after) {
            $validator->after($after);
        }

        return $validator->fails() ? $validator->errors()->messages() : [];
    }
}
