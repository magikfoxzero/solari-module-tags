<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Services\PartitionAppService;
use Tests\TestCase;

/**
 * A tag name is unique in its partition (the table's unique (name, partition_id)). Creating a tag
 * with a name the partition already has, or renaming one to it, was the constraint violation: 500
 * "Failed to create item" (2026-11-30, core's TenantIsolationPropertyTest). It is a 422 now; the
 * same name in another partition is no conflict.
 */
class TagNameUniqueTest extends TestCase
{
    use RefreshDatabase;

    private IdentityUser $system;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['tnu-mine', 'tnu-theirs'] as $p) {
            IdentityPartition::create(['record_id' => $p, 'name' => $p, 'is_active' => true]);
            app(PartitionAppService::class)->initializeDefaults($p, true);
        }
        $this->system = IdentityUser::create([
            'record_id' => 'tnu-system', 'partition_id' => 'tnu-mine', 'username' => 'tnusystem', 'email' => 'tnu@example.com',
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->system->setSystemUser(true);
        DB::table('tags')->insert([
            'record_id' => 'tnu-their-tag', 'name' => 'Shared name', 'partition_id' => 'tnu-theirs', 'created_by' => 'tnu-system',
            'is_public' => false, 'deleted' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function as()
    {
        return $this->authenticateAs($this->system, 'tnu-mine');
    }

    public function test_a_duplicate_name_in_the_partition_is_a_422_not_a_500(): void
    {
        $this->as()->postJson('/api/tags', ['name' => 'Shared name'])->assertStatus(201); // the other partition's tag is no conflict
        $this->as()->postJson('/api/tags', ['name' => 'Shared name'])->assertStatus(422)->assertJsonValidationErrors('name');

        $other = $this->as()->postJson('/api/tags', ['name' => 'Another'])->assertStatus(201)->json('result.record_id')
            ?? DB::table('tags')->where('name', 'Another')->value('record_id');
        $this->as()->putJson("/api/tags/{$other}", ['name' => 'Shared name'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->as()->putJson("/api/tags/{$other}", ['name' => 'Another', 'description' => 'same name, kept'])->assertOk();
    }

    /** An unknown tag gets no uniqueness rule (none scoped to a null partition): the controller's 404. */
    public function test_renaming_an_unknown_tag_is_a_404(): void
    {
        $this->as()->putJson('/api/tags/tnu-no-such-tag', ['name' => 'Shared name'])->assertNotFound();
        $this->as()->putJson('/api/tags/tnu-no-such-tag', ['name' => 'Brand new'])->assertNotFound();
    }
}
