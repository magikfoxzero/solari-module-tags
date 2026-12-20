<?php

namespace Tests\Feature\API;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use NewSolari\Identity\Services\PartitionAppService;
use Tests\TestCase;

/**
 * An update that loses a race with a soft delete answers 404 and stores nothing (DECISIONS-8C, lane D).
 *
 * Tag's PUT goes through core's MiniAppControllerTrait::updateWithPlugin(); this shows, through the
 * module's real route and middleware, that it gets core's fix. Setup copied from TagNameUniqueTest.
 *
 * Both cases soft-delete the record on an instance of its own, as MiniAppBase::deleteDataItem() does, then
 * the PUT carries on:
 *  - "after the write": fires on 'eloquent.saved', so the write is stored, then the re-read finds the row gone;
 *  - "before the write": fires on 'eloquent.retrieved', so the delete lands after updateWithPlugin's own find
 *    and before the write; the lock the write takes refuses it and nothing is stored.
 * The listener runs once. The retrieval that fires it in the second case is the third one (N=3), because
 * UpdateTagRequest::rules() reads the row first (storedTag(), a Builder::first), then systemTagDenied()'s `Tag::find($id)` (TagsController.php:105) runs before updateWithPlugin(), so updateWithPlugin's find is the third retrieval. The spec said N=2; a probe of the retrieval stack showed the form request's read.
 */
class TagUpdateRacingADeleteTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $user;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        IdentityPartition::create(['record_id' => 'tnu-mine', 'name' => 'tnu-mine', 'is_active' => true]);
        app(PartitionAppService::class)->initializeDefaults('tnu-mine', true);
        $this->user = IdentityUser::create([
            'record_id' => 'tnu-system', 'partition_id' => 'tnu-mine', 'username' => 'tnusystem', 'email' => 'tnu@example.com',
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->user->setSystemUser(true);
        $this->id = 'tnu-my-tag';
        DB::table('tags')->insert([
            'record_id' => $this->id, 'name' => 'Race tag', 'partition_id' => 'tnu-mine', 'created_by' => 'tnu-system',
            'is_public' => false, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function races(): array
    {
        return [
            'after the write' => ['eloquent.saved: ', true],
            'before the write' => ['eloquent.retrieved: ', false],
        ];
    }

    #[Test]
    #[DataProvider('races')]
    public function test_an_update_that_loses_a_race_with_a_soft_delete_answers_404_and_stores_nothing(string $event, bool $stored): void
    {
        $id = $this->id;
        $user = $this->user;
        $before = DB::table('tags')->where('record_id', $id)->value('name');
        $this->assertNotSame('Renamed in a race', $before);

        $done = false;
        $retrievals = 0;
        $fireOn = $stored ? 1 : 3;
        app(Dispatcher::class)->listen($event.Tag::class, function ($model) use (&$done, &$retrievals, $fireOn, $id, $user): void {
            if ($done || $model->getKey() !== $id || ++$retrievals < $fireOn) {
                return;
            }
            $done = true;
            Tag::withoutGlobalScopes()->findOrFail($id)->deleteWithValidation($user->record_id);
        });

        $response = $this->authenticateAs($this->user, 'tnu-mine')->putJson('/api/tags/'.$id, ['name' => 'Renamed in a race']);

        $this->assertTrue($done, 'the soft delete did not fire');
        $response->assertStatus(404);
        $response->assertExactJson(['value' => false, 'result' => 'Item not found', 'code' => 404]);
        $row = DB::table('tags')->where('record_id', $id)->first();
        $this->assertTrue((bool) $row->deleted);
        $this->assertSame($stored ? 'Renamed in a race' : $before, $row->name);
    }
}
