<?php

namespace Tests\Unit;

use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The display accessors of Tag (MUT8-KNOW, wave 8): the styled tag with its default colour and
 * icon, the popularity level by its thresholds (new, used, moderate at 10, popular at 50, very
 * popular at 100), and the display name with its category. The usage count is loaded with the row,
 * so no query is needed.
 */
class TagDisplayAccessorsTest extends TestCase
{
    #[Test]
    public function test_a_styled_tag_carries_its_fields_and_the_default_colour_and_icon(): void
    {
        $plain = $this->tagWithUses(['name' => 'Plain', 'description' => 'D', 'category' => 'Cat', 'is_public' => true], 4);

        $this->assertSame([
            'name' => 'Plain',
            'description' => 'D',
            'color' => '#6b7280',
            'icon' => 'tag',
            'category' => 'Cat',
            'usage_count' => 4,
            'style' => 'background-color: #6b7280; color: white; padding: 4px 12px; border-radius: 6px; display: inline-flex; align-items: center; gap: 6px;',
            'is_public' => true,
            'is_system' => false,
        ], $plain->styled_tag);

        $coloured = $this->tagWithUses(['name' => 'Red', 'color' => '#ff0000', 'icon' => 'star'], 0)->styled_tag;
        $this->assertSame('#ff0000', $coloured['color']);
        $this->assertSame('star', $coloured['icon']);
        $this->assertStringStartsWith('background-color: #ff0000; color: white;', $coloured['style']);
    }

    /** @return array<string, array{int, string}> */
    public static function popularity(): array
    {
        return [
            'none' => [0, 'new'], 'one' => [1, 'used'], 'nine' => [9, 'used'], 'ten' => [10, 'moderate'],
            'forty-nine' => [49, 'moderate'], 'fifty' => [50, 'popular'], 'ninety-nine' => [99, 'popular'],
            'hundred' => [100, 'very_popular'], 'more' => [1000, 'very_popular'],
        ];
    }

    #[Test]
    #[DataProvider('popularity')]
    public function test_the_popularity_level_follows_the_thresholds(int $uses, string $level): void
    {
        $this->assertSame($level, $this->tagWithUses(['name' => 'T'], $uses)->popularity_level);
    }

    #[Test]
    public function test_the_display_name_adds_the_category_when_there_is_one(): void
    {
        $this->assertSame('Tea (Drinks)', $this->tagWithUses(['name' => 'Tea', 'category' => 'Drinks'], 0)->display_name);
        $this->assertSame('Tea', $this->tagWithUses(['name' => 'Tea'], 0)->display_name);
    }

    /** @param array<string, mixed> $fields */
    private function tagWithUses(array $fields, int $uses): Tag
    {
        $tag = new Tag($fields);
        $tag->setRawAttributes($tag->getAttributes() + ['usage_count' => $uses]);

        return $tag;
    }
}
