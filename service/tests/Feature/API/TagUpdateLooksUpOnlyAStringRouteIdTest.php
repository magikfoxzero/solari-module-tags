<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\Requests\UpdateTagRequest;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * UpdateTagRequest looks the stored tag up by the route's id only when that id is a non-empty
 * string (storedTag()): the name rule then has the uniqueness rule of the tag's name space; an id
 * that is not a string (an array, as a request built without the router can carry) finds no tag and
 * the name rule has none. Through the router the id is always a URI segment, so this is reached by
 * building the request's route directly. (MUT8-KNOW, 2026-12-12: the equivalent entry for
 * storedTag()'s && rested on the router; MUT-8 "Dead code vs equivalent", revised 11:45.)
 */
class TagUpdateLooksUpOnlyAStringRouteIdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'part-tag-route', 'name' => 'Tag route ids', 'description' => 'x']);
        $user = IdentityUser::create([
            'record_id' => 'user-tag-route', 'partition_id' => $partition->record_id, 'username' => 'tagroute',
            'email' => 'tagroute@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        Tag::create([
            'record_id' => 'tag-route-01', 'partition_id' => $partition->record_id, 'name' => 'urgent',
            'description' => 'Urgent items', 'color' => 'red', 'is_public' => true, 'created_by' => $user->record_id,
        ]);
    }

    /** @return array<mixed> the name rule of an update whose route id is $id */
    private function nameRuleFor(mixed $id): array
    {
        $request = UpdateTagRequest::create('/api/tags/tag-route-01', 'PUT', []);
        $route = (new Route('PUT', 'api/tags/{id}', []))->bind($request);
        $route->setParameter('id', $id);
        $request->setRouteResolver(fn () => $route);

        return $request->rules()['name'];
    }

    #[Test]
    public function test_a_string_id_finds_the_tag_and_its_name_space(): void
    {
        $rule = $this->nameRuleFor('tag-route-01');
        $this->assertSame(['sometimes', 'string', 'max:100'], array_slice($rule, 0, 3));
        $this->assertCount(4, $rule, 'the uniqueness rule of the tag\'s name space');
    }

    #[Test]
    public function test_an_id_that_is_not_a_string_finds_no_tag(): void
    {
        $this->assertSame(['sometimes', 'string', 'max:100'], $this->nameRuleFor(['tag-route-01']));
    }
}
