<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\Tags\Models\Tag;
use NewSolari\Tags\Requests\StoreTagRequest;
use NewSolari\Tags\Requests\UpdateTagRequest;
use NewSolari\Tags\TagsPlugin;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every rule layer of a tag agrees with the tags table (CRUD's R4): description is a VARCHAR(255),
 * which the plugin's rules said while the requests and the model said 500 (the strictest layer
 * held: 256 to 500 characters passed the request and were refused by the plugin), and
 * source_plugin a VARCHAR(64), which the plugin said 100. On MySQL the sizes are also read from
 * the table (create_tags_tables).
 */
class TagRuleLayersTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $rules */
    private static function max(array $rules, string $field): ?int
    {
        $rule = $rules[$field] ?? null;
        $parts = is_string($rule) ? explode('|', $rule) : (is_array($rule) ? $rule : []);
        foreach ($parts as $part) {
            if (is_string($part) && preg_match('/^max:(\d+)$/', $part, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }

    #[Test]
    public function test_every_layer_takes_the_column_size(): void
    {
        $model = (new \ReflectionProperty(Tag::class, 'validations'))->getValue(new Tag);
        $this->assertIsArray($model);
        $layers = [
            'store request' => (new StoreTagRequest)->rules(),
            'update request' => (new UpdateTagRequest)->rules(),
            'plugin' => (new TagsPlugin)->getValidationRules(),
            'model' => $model,
        ];
        foreach ($layers as $layer => $rules) {
            $this->assertSame(255, self::max($rules, 'description'), "{$layer}: description");
            // product limits below the columns' 255, the same in every layer
            $this->assertSame(100, self::max($rules, 'name'), "{$layer}: name");
            $this->assertSame(20, self::max($rules, 'color'), "{$layer}: color");
            $this->assertSame(50, self::max($rules, 'icon'), "{$layer}: icon");
            $this->assertSame(100, self::max($rules, 'category'), "{$layer}: category");
        }
        foreach (['store request', 'plugin', 'model'] as $layer) {
            $this->assertSame(64, self::max($layers[$layer], 'source_plugin'), "{$layer}: source_plugin");
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            $sizes = [];
            foreach (DB::select('SELECT COLUMN_NAME AS c, CHARACTER_MAXIMUM_LENGTH AS l FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['tags']) as $row) {
                $sizes[(string) $row->c] = $row->l === null ? null : (int) $row->l;
            }
            $this->assertSame(255, $sizes['description'] ?? null);
            $this->assertSame(64, $sizes['source_plugin'] ?? null);
        }
    }
}
