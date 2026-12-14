<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Mockery;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Tags\TagsPlugin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A create that MiniAppBase::validateData() refuses logs 'Data validation failed' with the data it
 * checked: field names and their values only, the creator and the partition among them. Through
 * the route StoreTagRequest refuses such data first (a color over 20 characters), so the plugin's
 * refusal is reached by a direct call of createTagWithRelations(), as another module's code would
 * make it. (MUT8-KNOW, 2026-12-12: the equivalences of the mutants that turn the 'partition_id' or
 * the 'created_by' entry into a list item, `0 => bool`, rested on that only caller.)
 */
class TagCreateRefusedByTheValidatorLogsItsDataByFieldTest extends TestCase
{
    use RefreshDatabase;

    private const PARTITION = 'part-taglog';

    #[Test]
    public function test_a_refused_create_logs_named_fields_only(): void
    {
        IdentityPartition::create(['record_id' => self::PARTITION, 'name' => 'Tag create log']);
        $user = IdentityUser::create([
            'record_id' => 'user-taglog', 'partition_id' => self::PARTITION,
            'username' => 'taglog', 'email' => 'taglog@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->setSystemUser(true);
        Log::spy();

        try {
            (new TagsPlugin)->createTagWithRelations(['name' => 'urgent', 'color' => str_repeat('c', 21)], $user);
            $this->fail('a 21-character color was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('color', $e->errors());
        }

        $logged = null;
        Log::shouldHaveReceived('warning')->with('Data validation failed', Mockery::on(function ($context) use (&$logged): bool {
            $logged = $context;

            return true;
        }))->once();
        $this->assertIsArray($logged);
        $this->assertSame('tags-mini-app', $logged['plugin']);
        $this->assertIsArray($logged['data']);
        $this->assertSame('user-taglog', $logged['data']['created_by']);
        $this->assertSame(self::PARTITION, $logged['data']['partition_id']);
        $this->assertSame('urgent', $logged['data']['name']);
        $this->assertSame([], array_values(array_filter(array_keys($logged['data']), 'is_int')), 'the logged data holds a list item');
    }
}
