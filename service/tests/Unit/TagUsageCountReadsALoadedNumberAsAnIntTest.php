<?php

namespace Tests\Unit;

use NewSolari\Tags\Models\Tag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tag::getUsageCountAttribute() reads a usage_count loaded with the row (withUsageCount()'s COUNT(),
 * which a driver may hand over as text) as the int an (int) cast gives, whatever number it holds:
 * an integer string as that integer, a fractional one truncated, and one too large for an int as
 * PHP_INT_MAX, not a TypeError from the method's int return type (MUT8-KNOW, wave 8: MUT-8's "Who
 * can reach a method" - the accessor is public, so the values a query happens to give do not bound
 * what it is handed).
 */
class TagUsageCountReadsALoadedNumberAsAnIntTest extends TestCase
{
    #[Test]
    public function test_a_loaded_integer_string_is_read_as_that_integer(): void
    {
        $this->assertSame(12, $this->tagLoadedWith('12')->usage_count);
    }

    #[Test]
    public function test_a_loaded_fractional_number_is_truncated(): void
    {
        $this->assertSame(2, $this->tagLoadedWith('2.5')->usage_count);
    }

    #[Test]
    public function test_a_loaded_number_too_large_for_an_int_is_read_as_the_largest_int(): void
    {
        $this->assertSame(PHP_INT_MAX, $this->tagLoadedWith('99999999999999999999')->usage_count);
    }

    private function tagLoadedWith(string $usageCount): Tag
    {
        $tag = new Tag;
        $tag->setRawAttributes(['record_id' => 'tag-1', 'partition_id' => 'p-1', 'name' => 'Loaded', 'usage_count' => $usageCount]);

        return $tag;
    }
}
